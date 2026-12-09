import os
from pathlib import Path
import mysql.connector


def _load_dotenv():
    """Load key=value settings from local .env if present (without overriding OS env)."""
    env_path = Path(__file__).resolve().parent / ".env"
    if not env_path.is_file():
        return
    for raw_line in env_path.read_text(encoding="utf-8").splitlines():
        line = raw_line.strip()
        if not line or line.startswith("#") or "=" not in line:
            continue
        key, value = line.split("=", 1)
        key = key.strip()
        value = value.strip().strip('"').strip("'")
        if key:
            os.environ.setdefault(key, value)


def connect():
    _load_dotenv()
    kwargs = {
        "host": os.getenv("DB_HOST", "127.0.0.1"),
        "port": int(os.getenv("DB_PORT", "3306")),
        "user": os.getenv("DB_USER", "root"),
        "password": os.getenv("DB_PASSWORD", ""),
        "database": os.getenv("DB_NAME", "timusan_pos"),
    }
    if os.getenv("DB_SSL") == "1":
        kwargs["ssl_disabled"] = False
        ssl_ca = os.getenv("DB_SSL_CA", "").strip()
        if ssl_ca:
            kwargs["ssl_ca"] = ssl_ca
    return mysql.connector.connect(**kwargs)
