from fastapi import APIRouter
from app.core.modules import ModuleInfo

router = APIRouter()


@router.get("/ping")
def ping():
    return {"module": "sessions", "ok": True}


MODULE = ModuleInfo(key="sessions", version="0.1.0", router=router,
                    depends=["auth", "ranges"])
