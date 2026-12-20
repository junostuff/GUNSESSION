import argparse
import sys

from argon2 import PasswordHasher
from psycopg.types.json import Jsonb

from .core import modules as mods
from .core.db import connect


def migrate_all() -> None:
    found = mods.discover()
    with connect() as conn:
        for key in mods.order(found):
            mods.migrate(conn, key, found[key][1])


def cmd_init(a: argparse.Namespace) -> None:
    migrate_all()
    pw = sys.stdin.read().strip()
    if len(pw) < 12:
        sys.exit("Passwort zu kurz")
    with connect() as conn:
        conn.execute("UPDATE club_settings SET club_name=%s WHERE id=1", (a.club_name,))
        conn.execute(
            """INSERT INTO users(email,password_hash,first_name,last_name,role,status,approved_at)
               VALUES (%s,%s,%s,%s,'admin','active',now())
               ON CONFLICT (email) DO NOTHING""",
            (a.email.lower(), PasswordHasher().hash(pw), a.first, a.last),
        )
        conn.execute(
            "INSERT INTO audit_log(action,entity,details) VALUES ('init','system',%s)",
            (Jsonb({"admin": a.email.lower(), "club": a.club_name}),),
        )
    print("Init abgeschlossen.")


def main() -> None:
    p = argparse.ArgumentParser(prog="app.cli")
    sub = p.add_subparsers(dest="cmd", required=True)
    sub.add_parser("migrate").set_defaults(fn=lambda a: migrate_all())
    i = sub.add_parser("init")
    i.add_argument("--club-name", required=True)
    i.add_argument("--email", required=True)
    i.add_argument("--first", required=True)
    i.add_argument("--last", required=True)
    i.add_argument("--password-stdin", action="store_true", required=True)
    i.set_defaults(fn=cmd_init)
    a = p.parse_args()
    a.fn(a)


if __name__ == "__main__":
    main()
