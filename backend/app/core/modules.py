import importlib
import pkgutil
from dataclasses import dataclass, field
from pathlib import Path

import psycopg
from fastapi import APIRouter, FastAPI


@dataclass
class ModuleInfo:
    key: str
    version: str
    router: APIRouter | None = None
    depends: list[str] = field(default_factory=list)


def discover(package: str = "app.modules") -> dict[str, tuple[ModuleInfo, Path]]:
    pkg = importlib.import_module(package)
    found: dict[str, tuple[ModuleInfo, Path]] = {}
    for m in pkgutil.iter_modules(pkg.__path__):
        if not m.ispkg:
            continue
        mod = importlib.import_module(f"{package}.{m.name}.module")
        found[mod.MODULE.key] = (mod.MODULE, Path(mod.__file__).parent / "migrations")
    return found


def order(found: dict) -> list[str]:
    done: set[str] = set()
    result: list[str] = []

    def visit(k: str):
        if k in done:
            return
        for d in found[k][0].depends:
            visit(d)
        done.add(k)
        result.append(k)

    for k in sorted(found):
        visit(k)
    return result


def migrate(conn: psycopg.Connection, key: str, mig_dir: Path) -> None:
    conn.execute(
        """CREATE TABLE IF NOT EXISTS schema_migrations(
             module text, file text, applied_at timestamptz DEFAULT now(),
             PRIMARY KEY(module, file))"""
    )
    conn.commit()
    applied = {r[0] for r in conn.execute(
        "SELECT file FROM schema_migrations WHERE module=%s", (key,))}
    for f in sorted(mig_dir.glob("*.sql")):
        if f.name in applied:
            continue
        conn.execute(f.read_text(encoding="utf-8"))
        conn.execute(
            "INSERT INTO schema_migrations(module,file) VALUES (%s,%s)", (key, f.name))
        conn.commit()


def load_all(app: FastAPI, conn: psycopg.Connection,
             enabled: set[str] | None = None) -> list[str]:
    found = discover()
    loaded: list[str] = []
    for key in order(found):
        info, mig = found[key]
        if enabled is not None and key not in enabled:
            continue
        migrate(conn, key, mig)
        if info.router:
            app.include_router(info.router, prefix=f"/api/v1/{key}", tags=[key])
        loaded.append(key)
    return loaded
