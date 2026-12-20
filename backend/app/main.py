from contextlib import asynccontextmanager

from fastapi import FastAPI

from .core import modules as mods
from .core.config import settings
from .core.db import connect, pool


@asynccontextmanager
async def lifespan(_: FastAPI):
    pool.open()
    yield
    pool.close()


app = FastAPI(
    title="Schießbuch API",
    version=settings.app_version,
    docs_url="/api/docs",
    openapi_url="/api/openapi.json",
    lifespan=lifespan,
)

_enabled = {m.strip() for m in settings.enabled_modules.split(",") if m.strip()} or None
with connect() as _conn:
    LOADED = mods.load_all(app, _conn, _enabled)


@app.get("/api/v1/health")
def health():
    return {"status": "ok", "version": settings.app_version, "modules": LOADED}
