from fastapi import APIRouter
from app.core.modules import ModuleInfo

router = APIRouter()


@router.get("/ping")
def ping():
    return {"module": "auth", "ok": True}


MODULE = ModuleInfo(key="auth", version="0.1.0", router=router)
