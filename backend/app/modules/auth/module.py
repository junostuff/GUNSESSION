import time
import uuid
from typing import Literal

import pyotp
from fastapi import APIRouter, Depends, HTTPException, Request, Response
from pydantic import BaseModel, Field

from app.core.config import settings
from app.core.db import get_conn
from app.core.modules import ModuleInfo

from .deps import (
    COOKIE, DUMMY_HASH, SESSION_SECONDS, CurrentUser, audit, csrf_guard,
    current_user, make_token, ph, require_admin, require_staff, verify_password,
)

router = APIRouter(dependencies=[Depends(csrf_guard)])

EMAIL = r"^[^@ ]+@[^@ ]+\.[^@ ]+$"
WINDOW = 900  # Sekunden
_attempts: dict[str, list[float]] = {}


def _count(key: str) -> int:
    now = time.time()
    lst = [t for t in _attempts.get(key, []) if now - t < WINDOW]
    _attempts[key] = lst
    return len(lst)


def _hit(key: str) -> None:
    _attempts.setdefault(key, []).append(time.time())


def _ip(request: Request) -> str:
    return request.client.host if request.client else "?"


def _user_row(r) -> dict:
    return {
        "id": str(r[0]), "email": r[1], "first_name": r[2], "last_name": r[3],
        "member_no": r[4], "role": r[5], "status": r[6],
        "created_at": r[7].isoformat() if len(r) > 7 and r[7] else None,
    }


class LoginIn(BaseModel):
    email: str = Field(max_length=254)
    password: str = Field(max_length=256)
    totp: str | None = Field(default=None, max_length=10)


class RegisterIn(BaseModel):
    email: str = Field(pattern=EMAIL, max_length=254)
    password: str = Field(min_length=12, max_length=256)
    first_name: str = Field(min_length=1, max_length=80)
    last_name: str = Field(min_length=1, max_length=80)
    member_no: str | None = Field(default=None, max_length=40)


class PasswordIn(BaseModel):
    current: str = Field(max_length=256)
    new: str = Field(min_length=12, max_length=256)


class RoleIn(BaseModel):
    role: Literal["shooter", "range_officer", "admin"]


@router.post("/login")
def login(body: LoginIn, request: Request, response: Response, conn=Depends(get_conn)):
    email = body.email.strip().lower()
    ip = _ip(request)
    if _count(f"e:{email}") >= 5 or _count(f"i:{ip}") >= 30:
        raise HTTPException(429, "Zu viele Fehlversuche. Bitte in 15 Minuten erneut versuchen.")
    row = conn.execute(
        "SELECT id,password_hash,status,totp_enabled,totp_secret FROM users WHERE email=%s", (email,)
    ).fetchone()
    ok = verify_password(row[1] if row else DUMMY_HASH, body.password)
    if not row or not ok:
        _hit(f"e:{email}"); _hit(f"i:{ip}")
        audit(conn, None, "login_failed", "user", None, {"email": email, "ip": ip})
        conn.commit()
        raise HTTPException(401, "E-Mail oder Passwort falsch")
    if row[2] == "pending":
        raise HTTPException(403, "Dein Konto wartet noch auf Freigabe durch den Verein.")
    if row[2] != "active":
        raise HTTPException(403, "Dein Konto ist gesperrt.")
    if row[3]:
        if not body.totp:
            raise HTTPException(401, "totp_required")
        if not pyotp.TOTP(row[4]).verify(body.totp.strip(), valid_window=1):
            _hit(f"e:{email}"); _hit(f"i:{ip}")
            audit(conn, str(row[0]), "login_failed_totp", "user", row[0], {"ip": ip})
            conn.commit()
            raise HTTPException(401, "Code falsch")
    user = conn.execute(
        "SELECT id,email,first_name,last_name,member_no,role,status FROM users WHERE id=%s", (row[0],)
    ).fetchone()
    audit(conn, str(row[0]), "login", "user", row[0], {"ip": ip})
    response.set_cookie(
        COOKIE, make_token(str(row[0])), max_age=SESSION_SECONDS, httponly=True, samesite="lax",
        secure=settings.cookie_secure or request.url.scheme == "https", path="/",
    )
    return _user_row(user)


@router.post("/logout")
def logout(request: Request, response: Response, conn=Depends(get_conn)):
    response.delete_cookie(COOKIE, path="/")
    return {"ok": True}


@router.get("/me")
def me(user: CurrentUser = Depends(current_user)):
    return user.as_dict()


@router.post("/register", status_code=201)
def register(body: RegisterIn, request: Request, conn=Depends(get_conn)):
    ip = _ip(request)
    if _count(f"r:{ip}") >= 10:
        raise HTTPException(429, "Zu viele Anfragen. Bitte später erneut versuchen.")
    _hit(f"r:{ip}")
    member_no = (body.member_no or "").strip() or None
    row = conn.execute(
        """INSERT INTO users(email,password_hash,first_name,last_name,member_no)
           VALUES (%s,%s,%s,%s,%s) ON CONFLICT (email) DO NOTHING RETURNING id""",
        (body.email.strip().lower(), ph.hash(body.password), body.first_name.strip(),
         body.last_name.strip(), member_no),
    ).fetchone()
    if not row:
        raise HTTPException(409, "Diese E-Mail-Adresse ist bereits registriert.")
    audit(conn, str(row[0]), "register", "user", row[0], {"ip": ip})
    return {"ok": True, "message": "Registrierung eingegangen. Der Verein schaltet dein Konto frei."}


@router.post("/me/password")
def change_password(body: PasswordIn, user: CurrentUser = Depends(current_user), conn=Depends(get_conn)):
    h = conn.execute("SELECT password_hash FROM users WHERE id=%s::uuid", (user.id,)).fetchone()[0]
    if not verify_password(h, body.current):
        raise HTTPException(400, "Das aktuelle Passwort ist falsch.")
    conn.execute("UPDATE users SET password_hash=%s WHERE id=%s::uuid", (ph.hash(body.new), user.id))
    audit(conn, user.id, "password_change", "user", user.id)
    return {"ok": True}


@router.get("/users")
def list_users(q: str | None = None, status: str | None = None,
               user: CurrentUser = Depends(require_staff), conn=Depends(get_conn)):
    sql = "SELECT id,email,first_name,last_name,member_no,role,status,created_at FROM users WHERE true"
    params: list = []
    if q and q.strip():
        like = "%" + q.strip() + "%"
        sql += " AND ((first_name || ' ' || last_name) ILIKE %s OR email ILIKE %s OR member_no ILIKE %s)"
        params += [like, like, like]
    if status in ("pending", "active", "disabled"):
        sql += " AND status=%s::user_status"
        params.append(status)
    sql += " ORDER BY (status='pending') DESC, last_name, first_name LIMIT 500"
    return [_user_row(r) for r in conn.execute(sql, params).fetchall()]


def _transition(uid: uuid.UUID, new: str, allowed_from: tuple, action: str,
                actor: CurrentUser, conn) -> dict:
    row = conn.execute("SELECT role,status FROM users WHERE id=%s FOR UPDATE", (uid,)).fetchone()
    if not row:
        raise HTTPException(404, "Benutzer nicht gefunden")
    if actor.role != "admin" and row[0] != "shooter":
        raise HTTPException(403, "Keine Berechtigung für dieses Konto")
    if row[1] not in allowed_from:
        raise HTTPException(409, "Aktion im aktuellen Status nicht möglich")
    if new == "disabled" and str(uid) == actor.id:
        raise HTTPException(400, "Das eigene Konto kann nicht gesperrt werden.")
    if new == "active" and row[1] == "pending":
        conn.execute(
            "UPDATE users SET status='active', approved_by=%s::uuid, approved_at=now() WHERE id=%s",
            (actor.id, uid))
    else:
        conn.execute("UPDATE users SET status=%s::user_status WHERE id=%s", (new, uid))
    audit(conn, actor.id, action, "user", uid)
    return {"ok": True}


@router.post("/users/{uid}/approve")
def approve(uid: uuid.UUID, actor: CurrentUser = Depends(require_staff), conn=Depends(get_conn)):
    return _transition(uid, "active", ("pending",), "user_approve", actor, conn)


@router.post("/users/{uid}/disable")
def disable(uid: uuid.UUID, actor: CurrentUser = Depends(require_staff), conn=Depends(get_conn)):
    return _transition(uid, "disabled", ("pending", "active"), "user_disable", actor, conn)


@router.post("/users/{uid}/enable")
def enable(uid: uuid.UUID, actor: CurrentUser = Depends(require_staff), conn=Depends(get_conn)):
    return _transition(uid, "active", ("disabled",), "user_enable", actor, conn)


@router.put("/users/{uid}/role")
def set_role(uid: uuid.UUID, body: RoleIn, actor: CurrentUser = Depends(require_admin),
             conn=Depends(get_conn)):
    if str(uid) == actor.id:
        raise HTTPException(400, "Die eigene Rolle kann nicht geändert werden.")
    r = conn.execute("UPDATE users SET role=%s::user_role WHERE id=%s RETURNING id", (body.role, uid)).fetchone()
    if not r:
        raise HTTPException(404, "Benutzer nicht gefunden")
    audit(conn, actor.id, "user_role", "user", uid, {"role": body.role})
    return {"ok": True}


MODULE = ModuleInfo(key="auth", version="0.2.0", router=router)
