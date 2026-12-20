import os
from pydantic_settings import BaseSettings, SettingsConfigDict


class Settings(BaseSettings):
    model_config = SettingsConfigDict(
        env_file=os.getenv("SCHIESSBUCH_ENV", "/var/www/schiessbuch/shared/.env"),
        extra="ignore",
    )
    database_url: str
    app_secret: str
    upload_signing_secret: str
    uploads_dir: str = "/var/www/schiessbuch/shared/uploads"
    enabled_modules: str = ""  # leer = alle Module
    app_version: str = "0.2.0"
    cookie_secure: bool = False  # true erzwingt das Secure-Flag am Session-Cookie


settings = Settings()
