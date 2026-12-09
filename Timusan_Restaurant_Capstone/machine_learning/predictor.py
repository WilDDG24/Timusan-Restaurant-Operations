from __future__ import annotations

from copy import deepcopy
from datetime import date, timedelta
import threading
import pandas as pd
from db import connect
from forecasting import MODEL_DIR, ensure_ml_prediction_schema, forecast_ingredient_week

_JOB_LOCK = threading.Lock()
_STOP_EVENT = threading.Event()
_JOB_STATE = {
    "status": "idle",  # idle | running | stopping | completed | stopped | error
    "processed": 0,
    "total": 0,
    "current_ingredient": "",
    "predictions": [],
    "summary": None,
    "error": None,
}


def _build_summary(output: list[dict]) -> dict:
    rf_count = sum(1 for row in output if str(row["model_version"]).startswith("random_forest"))
    learning_count = len(output) - rf_count
    max_days = max((int(row["history_days"]) for row in output), default=0)
    return {
        "total_ingredients": len(output),
        "trained_rf_count": rf_count,
        "learning_count": learning_count,
        "max_history_days": max_days,
    }


def predict_all(
    stop_event: threading.Event | None = None,
    progress_cb=None,
    force_retrain: bool = False,
) -> dict:
    conn = connect()
    try:
        ensure_ml_prediction_schema(conn)
        ingredients = pd.read_sql(
            "SELECT id, name, unit, current_stock, reorder_level FROM ingredients WHERE active=1 ORDER BY name",
            conn,
        )
        history = pd.read_sql(
            "SELECT ingredient_id, consumption_date, quantity FROM daily_consumption ORDER BY consumption_date",
            conn,
        )

        total = len(ingredients)
        output: list[dict] = []
        stopped = False
        target_date = date.today() + timedelta(days=1)
        cur = conn.cursor()

        try:
            for idx, (_, ing) in enumerate(ingredients.iterrows(), start=1):
                if stop_event is not None and stop_event.is_set():
                    stopped = True
                    break

                if progress_cb is not None:
                    progress_cb(idx - 1, total, str(ing["name"]))

                hist = history[history["ingredient_id"] == ing["id"]].copy()
                forecast = forecast_ingredient_week(
                    ing.to_dict(),
                    hist,
                    force_retrain=force_retrain,
                )

                if stop_event is not None and stop_event.is_set():
                    stopped = True
                    break

                output.append(forecast)
                cur.execute(
                    """INSERT INTO ml_predictions
                    (ingredient_id, prediction_date, predicted_consumption, predicted_week_consumption,
                     current_stock, recommended_restock, recommended_week_restock, restock_by_date,
                     learning_stage, history_days, model_version)
                    VALUES (%s, %s, %s, %s, %s, %s, %s, %s, %s, %s, %s)""",
                    (
                        forecast["ingredient_id"],
                        target_date,
                        forecast["predicted_consumption"],
                        forecast["predicted_week_consumption"],
                        forecast["current_stock"],
                        forecast["recommended_restock"],
                        forecast["recommended_week_restock"],
                        forecast["restock_by_date"],
                        forecast["learning_stage"],
                        forecast["history_days"],
                        forecast["model_version"],
                    ),
                )

                if progress_cb is not None:
                    progress_cb(idx, total, str(ing["name"]))
        finally:
            cur.close()

        conn.commit()

        return {
            "predictions": output,
            "summary": _build_summary(output),
            "stopped": stopped,
        }
    finally:
        conn.close()


def _run_job(force_retrain: bool) -> None:
    def on_progress(processed: int, total: int, name: str) -> None:
        with _JOB_LOCK:
            _JOB_STATE["processed"] = processed
            _JOB_STATE["total"] = total
            _JOB_STATE["current_ingredient"] = name

    try:
        result = predict_all(
            stop_event=_STOP_EVENT,
            progress_cb=on_progress,
            force_retrain=force_retrain,
        )
        with _JOB_LOCK:
            _JOB_STATE["predictions"] = result["predictions"]
            _JOB_STATE["summary"] = result["summary"]
            _JOB_STATE["current_ingredient"] = ""
            _JOB_STATE["status"] = "stopped" if result["stopped"] else "completed"
    except Exception as exc:
        with _JOB_LOCK:
            _JOB_STATE["status"] = "error"
            _JOB_STATE["error"] = str(exc)
            _JOB_STATE["current_ingredient"] = ""


def start_prediction_job(force_retrain: bool = False) -> tuple[dict, bool]:
    """Start background training/forecasting; returns (state, started)."""
    with _JOB_LOCK:
        if _JOB_STATE["status"] in ("running", "stopping"):
            return deepcopy(_JOB_STATE), False

        _STOP_EVENT.clear()
        _JOB_STATE.update({
            "status": "running",
            "processed": 0,
            "total": 0,
            "current_ingredient": "Preparing data...",
            "predictions": [],
            "summary": None,
            "error": None,
        })
        thread = threading.Thread(target=_run_job, args=(force_retrain,), daemon=True)
        thread.start()
        return deepcopy(_JOB_STATE), True


def get_job_status() -> dict:
    with _JOB_LOCK:
        return deepcopy(_JOB_STATE)


def stop_prediction_job() -> dict:
    with _JOB_LOCK:
        if _JOB_STATE["status"] == "running":
            _STOP_EVENT.set()
            _JOB_STATE["status"] = "stopping"
        return deepcopy(_JOB_STATE)


def reset_ml_state() -> tuple[dict, int]:
    """Clear saved .joblib models, training report, and ml_predictions history."""
    with _JOB_LOCK:
        if _JOB_STATE["status"] in ("running", "stopping"):
            return {"error": "Stop training before resetting predictions."}, 409

        deleted_models = 0
        if MODEL_DIR.exists():
            for model_file in MODEL_DIR.glob("*.joblib"):
                model_file.unlink()
                deleted_models += 1
            report_file = MODEL_DIR / "training_report.json"
            if report_file.exists():
                report_file.unlink()

        conn = connect()
        try:
            ensure_ml_prediction_schema(conn)
            cur = conn.cursor()
            cur.execute("DELETE FROM ml_predictions")
            deleted_predictions = cur.rowcount
            cur.close()
            conn.commit()
        finally:
            conn.close()

        _STOP_EVENT.clear()
        _JOB_STATE.update({
            "status": "idle",
            "processed": 0,
            "total": 0,
            "current_ingredient": "",
            "predictions": [],
            "summary": None,
            "error": None,
        })
        return {
            "status": "reset",
            "deleted_models": deleted_models,
            "deleted_predictions": int(deleted_predictions or 0),
        }, 200
