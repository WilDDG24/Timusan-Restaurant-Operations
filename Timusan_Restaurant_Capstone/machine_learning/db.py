import os
import mysql.connector


def connect():
    kwargs = {
        "host": os.getenv("DB_HOST", "127.0.0.1"),
        "port": int(os.getenv("DB_PORT", "3306")),
        "user": os.getenv("DB_USER", "root"),
        "password": os.getenv("DB_PASSWORD", ""),
        "database": os.getenv("DB_NAME", "timusan_pos"),
    }
    if os.getenv("DB_SSL") == "1":
        kwargs["ssl_disabled"] = False
    return mysql.connector.connect(**kwargs)
