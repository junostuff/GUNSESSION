from fastapi import APIRouter
from app.core.modules import ModuleInfo

router = APIRouter()


@router.get("/ping")
def ping():
    return {"module": "ranges", "ok": True}


MODULE = ModuleInfo(key="ranges", version="0.1.0", router=router)
