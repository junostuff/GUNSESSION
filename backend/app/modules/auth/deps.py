import time
from dataclasses import asdict, dataclass

import jwt
from argon2 import PasswordHasher
from argon2.exceptions import InvalidHashError, VerificationError
from fastapi import Depends, HTTPException, Request
from psycopg.types.json import Jsonb

from app.core.config import settings
from app.core.db import get_conn

COOKIE = "sb_session"
SESSION_SECONDS = 8 * 3600
ROLES = ("shooter", "range_officer", "admin")

ph = PasswordHasher()
DUMMY_HASH = ph.hash("dummy-password-for-timing")


@dataclass
class CurrentUser:
    id: str
    email: str
    first_name: str
    last_name: str
    member_no: str | None
    role: str

    def as_dict(self) -> dict:
        return asdict(self)


def csrf_guard(request: Request) -> None:
    if request.method not in ("GET", "HEAD", "OPTIONS") and request.headers.get("x-sb-csrf") != "1":
        raise HTTPException(403, "Anfrage abgelehnt (CSRF-Schutz)")


def make_token(user_id: str) -> str:
    now = int(time.time())
    return jwt.encode(
        {"sub": str(user_id), "iat": now, "exp": now + SESSION_SECONDS},
        settings.app_secret,
        algorithm="HS256",
    )


def verify_password(password_hash: str, password: str) -> bool:
    try:
        return ph.verify(password_hash, password)
    except (VerificationError, InvalidHashError):
        return False


def audit(conn, actor_id, action: str, entity: str, entity_id=None, details: dict | None = None) -> None:
    conn.execute(
        "INSERT INTO audit_log(actor_id,action,entity,entity_id,details) VALUES (%s::uuid,%s,%s,%s,%s)",
        (actor_id, action, entity, None if entity_id is None else str(entity_id), Jsonb(details or {})),
    )


def current_user(request: Request, conn=Depends(get_conn)) -> CurrentUser:
    token = request.cookies.get(COOKIE)
    if not token:
        raise HTTPException(401, "Nicht angemeldet")
    try:
        data = jwt.decode(token, settings.app_secret, algorithms=["HS256"])
    except jwt.PyJWTError:
        raise HTTPException(401, "Sitzung abgelaufen")
    row = conn.execute(
        "SELECT id,email,first_name,last_name,member_no,role,status FROM users WHERE id=%s::uuid",
        (data["sub"],),
    ).fetchone()
    if not row or row[6] != "active":
        raise HTTPException(401, "Nicht angemeldet")
    return CurrentUser(str(row[0]), row[1], row[2], row[3], row[4], row[5])


def require_role(*roles: str):
    def dep(user: CurrentUser = Depends(current_user)) -> CurrentUser:
        if user.role not in roles:
            raise HTTPException(403, "Keine Berechtigung")
        return user

    return dep


require_staff = require_role("range_officer", "admin")
require_admin = require_role("admin")
