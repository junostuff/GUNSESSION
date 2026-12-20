import psycopg
from psycopg_pool import ConnectionPool
from .config import settings

pool = ConnectionPool(settings.database_url, min_size=1, max_size=10, open=False)


def get_conn():
    with pool.connection() as conn:
        yield conn


def connect() -> psycopg.Connection:
    return psycopg.connect(settings.database_url)
