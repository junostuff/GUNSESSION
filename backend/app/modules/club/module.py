from fastapi import APIRouter, Depends
from pydantic import BaseModel, Field

from app.core.db import get_conn
from app.core.modules import ModuleInfo
from app.modules.auth.deps import CurrentUser, audit, csrf_guard, require_admin, require_staff

router = APIRouter(dependencies=[Depends(csrf_guard)])


class ClubIn(BaseModel):
    club_name: str = Field(min_length=1, max_length=120)
    address: str | None = Field(default=None, max_length=300)


@router.get("/public")
def public(conn=Depends(get_conn)):
    row = conn.execute("SELECT club_name, logo_path IS NOT NULL FROM club_settings WHERE id=1").fetchone()
    return {"club_name": row[0], "has_logo": row[1]}


@router.get("/settings")
def get_settings(user: CurrentUser = Depends(require_staff), conn=Depends(get_conn)):
    r = conn.execute(
        "SELECT club_name,address,checkin_dedupe_minutes,auto_confirm FROM club_settings WHERE id=1"
    ).fetchone()
    return {"club_name": r[0], "address": r[1], "checkin_dedupe_minutes": r[2], "auto_confirm": r[3]}


@router.put("/settings")
def put_settings(body: ClubIn, user: CurrentUser = Depends(require_admin), conn=Depends(get_conn)):
    address = (body.address or "").strip() or None
    conn.execute(
        "UPDATE club_settings SET club_name=%s, address=%s, updated_at=now() WHERE id=1",
        (body.club_name.strip(), address),
    )
    audit(conn, user.id, "club_update", "club_settings", 1, {"club_name": body.club_name.strip()})
    return {"ok": True}


MODULE = ModuleInfo(key="club", version="0.2.0", router=router, depends=["auth"])
