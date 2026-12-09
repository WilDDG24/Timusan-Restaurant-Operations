"""Shared daily date-grid, progressive model training, and 7-day restock forecasting."""
from __future__ import annotations

from datetime import date, timedelta
from pathlib import Path
import joblib
import pandas as pd
from sklearn.ensemble import RandomForestRegressor
from sklearn.metrics import mean_absolute_error, mean_squared_error, r2_score

FEATURE_COLS = ["day_of_week", "month", "is_weekend", "lag_1", "lag_7", "rolling_7"]
MODEL_DIR = Path(__file__).parent / "models"


def ensure_ml_prediction_schema(conn) -> None:
    """Ensure ml_predictions has the weekly forecast and learning-stage columns."""
    required_columns = {
        "predicted_week_consumption": "ADD COLUMN predicted_week_consumption DECIMAL(12,3) NOT NULL DEFAULT 0 AFTER predicted_consumption",
        "recommended_week_restock": "ADD COLUMN recommended_week_restock DECIMAL(12,3) NOT NULL DEFAULT 0 AFTER recommended_restock",
        "restock_by_date": "ADD COLUMN restock_by_date DATE NULL AFTER recommended_week_restock",
        "learning_stage": "ADD COLUMN learning_stage VARCHAR(80) NULL AFTER restock_by_date",
        "history_days": "ADD COLUMN history_days INT NOT NULL DEFAULT 0 AFTER learning_stage",
    }
    cur = conn.cursor()
    try:
        cur.execute("SHOW COLUMNS FROM ml_predictions")
        existing = {row[0] for row in cur.fetchall()}
        alters = [ddl for col, ddl in required_columns.items() if col not in existing]
        if alters:
            cur.execute("ALTER TABLE ml_predictions " + ", ".join(alters))
            conn.commit()
    finally:
        cur.close()


def build_daily_series(hist_df: pd.DataFrame, reference_date: date | None = None) -> pd.DataFrame:
    """Build a continuous daily consumption grid filling zero-sales days as 0.0."""
    if hist_df.empty:
        return pd.DataFrame(columns=["consumption_date", "quantity"])

    ref = reference_date or date.today()
    df = hist_df.copy()
    df["consumption_date"] = pd.to_datetime(df["consumption_date"]).dt.date
    df["quantity"] = df["quantity"].astype(float)
    grouped = df.groupby("consumption_date", as_index=False)["quantity"].sum()

    min_date = grouped["consumption_date"].min()
    max_date = grouped["consumption_date"].max()
    end_date = ref if 0 <= (ref - max_date).days <= 14 else max_date

    full_dates = pd.date_range(start=min_date, end=end_date, freq="D")
    lookup = dict(zip(grouped["consumption_date"], grouped["quantity"]))
    rows = [{"consumption_date": pd.Timestamp(d), "quantity": max(0.0, float(lookup.get(d.date(), 0.0)))} for d in full_dates]
    return pd.DataFrame(rows)


def make_lag_features(daily_df: pd.DataFrame) -> pd.DataFrame:
    """Create calendar and 7-day lag features from a continuous daily series."""
    if daily_df.empty:
        return pd.DataFrame(columns=["consumption_date", "quantity", *FEATURE_COLS])

    df = daily_df.sort_values("consumption_date").copy()
    df["consumption_date"] = pd.to_datetime(df["consumption_date"])
    df["day_of_week"] = df["consumption_date"].dt.dayofweek
    df["month"] = df["consumption_date"].dt.month
    df["is_weekend"] = (df["day_of_week"] >= 5).astype(int)
    df["lag_1"] = df["quantity"].shift(1)
    df["lag_7"] = df["quantity"].shift(7)
    df["rolling_7"] = df["quantity"].shift(1).rolling(7, min_periods=7).mean()
    return df.dropna().reset_index(drop=True)


def train_ingredient_bundle(ingredient_id: int, daily_df: pd.DataFrame) -> dict:
    """Train and persist a RandomForestRegressor once at least 14 daily records exist."""
    MODEL_DIR.mkdir(exist_ok=True)
    history_days = len(daily_df)
    frame = make_lag_features(daily_df)

    if history_days < 14 or len(frame) < 7:
        return {
            "ingredient_id": int(ingredient_id),
            "status": "learning_baseline",
            "history_days": history_days,
            "usable_rows": len(frame),
            "message": "Using progressive daily/weekly baseline until 14 daily records are collected for Random Forest.",
        }

    X, y = frame[FEATURE_COLS], frame["quantity"]
    metrics = None
    is_evaluated = len(frame) >= 20

    if is_evaluated:
        split = max(1, int(len(frame) * 0.8))
        if len(frame) - split >= 2:
            eval_model = RandomForestRegressor(n_estimators=250, random_state=42, min_samples_leaf=2)
            eval_model.fit(X.iloc[:split], y.iloc[:split])
            pred = eval_model.predict(X.iloc[split:])
            metrics = {
                "mae": round(float(mean_absolute_error(y.iloc[split:], pred)), 4),
                "rmse": round(float(mean_squared_error(y.iloc[split:], pred) ** 0.5), 4),
                "r2": round(float(r2_score(y.iloc[split:], pred)), 4),
            }

    model = RandomForestRegressor(
        n_estimators=250 if is_evaluated else 200,
        random_state=42,
        min_samples_leaf=2 if is_evaluated else 1,
    )
    model.fit(X, y)

    trained_through = pd.Timestamp(daily_df["consumption_date"].max()).date().isoformat()
    stage = f"Random Forest ({history_days}d)" if is_evaluated else f"Random Forest ({history_days}d · warming up)"
    model_version = "random_forest_v2" if is_evaluated else "random_forest_warmup_v2"
    path = MODEL_DIR / f"ingredient_{int(ingredient_id)}.joblib"

    bundle = {
        "model": model,
        "features": FEATURE_COLS,
        "trained_through": trained_through,
        "history_days": history_days,
        "stage": stage,
        "model_version": model_version,
        "metrics": metrics,
    }
    joblib.dump(bundle, path)

    report = {
        "ingredient_id": int(ingredient_id),
        "status": "trained" if is_evaluated else "trained_warmup",
        "history_days": history_days,
        "usable_rows": len(frame),
        "trained_through": trained_through,
        "model_file": path.name,
    }
    if metrics is not None:
        report["metrics"] = metrics
    return report


def _load_or_refresh_bundle(ingredient_id: int, daily_df: pd.DataFrame, force_retrain: bool = False) -> dict | None:
    """Return an up-to-date Random Forest bundle when >= 14 days exist, retraining on new dates."""
    history_days = len(daily_df)
    if history_days < 14:
        return None

    latest_date = pd.Timestamp(daily_df["consumption_date"].max()).date().isoformat()
    path = MODEL_DIR / f"ingredient_{int(ingredient_id)}.joblib"
    if not force_retrain and path.exists():
        try:
            bundle = joblib.load(path)
            if (
                isinstance(bundle, dict)
                and bundle.get("trained_through") == latest_date
                and int(bundle.get("history_days", 0)) == history_days
                and bundle.get("model") is not None
            ):
                return bundle
        except Exception:
            pass

    train_ingredient_bundle(ingredient_id, daily_df)
    if path.exists():
        return joblib.load(path)
    return None


def _predict_next_day(vals: list[float], target_date: date, bundle: dict | None, history_days: int) -> float:
    """Predict a single calendar day's consumption using the active learning stage."""
    if history_days == 0 or not vals:
        return 0.0

    if bundle is not None:
        dow = target_date.weekday()
        row = pd.DataFrame([{
            "day_of_week": dow,
            "month": target_date.month,
            "is_weekend": int(dow >= 5),
            "lag_1": vals[-1],
            "lag_7": vals[-7] if len(vals) >= 7 else vals[-1],
            "rolling_7": sum(vals[-7:]) / min(7, len(vals)),
        }])
        return max(0.0, float(bundle["model"].predict(row[bundle["features"]])[0]))

    if history_days >= 7 and len(vals) >= 7:
        rolling_7 = sum(vals[-7:]) / 7.0
        lag_7 = vals[-7]
        lag_1 = vals[-1]
        return max(0.0, 0.5 * rolling_7 + 0.3 * lag_7 + 0.2 * lag_1)

    if len(vals) == 1:
        return max(0.0, vals[0])

    overall_mean = sum(vals) / len(vals)
    return max(0.0, 0.65 * overall_mean + 0.35 * vals[-1])


def forecast_ingredient_week(
    ing: dict,
    hist_df: pd.DataFrame,
    reference_date: date | None = None,
    force_retrain: bool = False,
) -> dict:
    """Generate tomorrow + 7-day forecast and restock timing for one ingredient."""
    ref = reference_date or date.today()
    daily_df = build_daily_series(hist_df, reference_date=ref)
    history_days = len(daily_df)
    vals = daily_df["quantity"].astype(float).tolist() if history_days > 0 else []
    bundle = _load_or_refresh_bundle(int(ing["id"]), daily_df, force_retrain=force_retrain)

    if history_days == 0:
        learning_stage = "Day 0 · Initial stock"
        model_version = "initial_stock_v1"
    elif history_days <= 6:
        learning_stage = f"Day {history_days} · Daily learning"
        model_version = f"daily_adaptive_d{history_days}"
    elif bundle is None:
        learning_stage = f"Day {history_days} · Weekly pattern"
        model_version = f"weekday_rolling_d{history_days}"
    else:
        learning_stage = str(bundle.get("stage", f"Random Forest ({history_days}d)"))
        model_version = str(bundle.get("model_version", "random_forest_v2"))

    current_stock = float(ing["current_stock"])
    reorder_level = float(ing["reorder_level"])
    sim_stock = current_stock
    restock_by_date: date | None = ref if current_stock <= reorder_level else None
    days_until_reorder: int | None = 0 if current_stock <= reorder_level else None

    daily_forecast = []
    sim_vals = list(vals)
    for offset in range(1, 8):
        f_date = ref + timedelta(days=offset)
        day_pred = _predict_next_day(sim_vals, f_date, bundle, history_days)
        sim_vals.append(day_pred)
        sim_stock = max(0.0, sim_stock - day_pred)
        if restock_by_date is None and sim_stock <= reorder_level:
            restock_by_date = f_date
            days_until_reorder = offset
        daily_forecast.append({
            "date": f_date.isoformat(),
            "day_label": f_date.strftime("%a %b %d"),
            "predicted_consumption": round(day_pred, 3),
            "projected_stock": round(sim_stock, 3),
        })

    predicted_tomorrow = daily_forecast[0]["predicted_consumption"]
    predicted_week = sum(item["predicted_consumption"] for item in daily_forecast)
    restock_tomorrow = max(0.0, predicted_tomorrow + reorder_level - current_stock)
    restock_week = max(0.0, predicted_week + reorder_level - current_stock)

    if history_days == 0 and current_stock > reorder_level:
        restock_timing_label = "Collecting Day 1 sales"
    elif days_until_reorder == 0:
        restock_timing_label = "Restock today"
    elif days_until_reorder == 1 and restock_by_date is not None:
        restock_timing_label = f"Tomorrow ({restock_by_date.strftime('%b %d')})"
    elif days_until_reorder is not None and restock_by_date is not None:
        restock_timing_label = f"In {days_until_reorder} days ({restock_by_date.strftime('%b %d')})"
    else:
        restock_timing_label = "Covered 7+ days"

    if (predicted_tomorrow > 0 and current_stock <= predicted_tomorrow) or (days_until_reorder is not None and days_until_reorder <= 2 and (predicted_week > 0 or current_stock <= reorder_level)):
        priority = "Urgent"
    elif days_until_reorder is not None or current_stock <= predicted_week + reorder_level:
        priority = "Restock soon"
    else:
        priority = "Monitor"

    avg_daily = predicted_week / 7.0
    days_of_supply = round(current_stock / avg_daily, 1) if avg_daily > 0 else None

    return {
        "ingredient_id": int(ing["id"]),
        "ingredient": ing["name"],
        "unit": ing["unit"],
        "history_days": history_days,
        "learning_stage": learning_stage,
        "model_version": model_version,
        "predicted_consumption": round(predicted_tomorrow, 3),
        "predicted_week_consumption": round(predicted_week, 3),
        "current_stock": round(current_stock, 3),
        "reorder_level": round(reorder_level, 3),
        "recommended_restock": round(restock_tomorrow, 3),
        "recommended_week_restock": round(restock_week, 3),
        "restock_by_date": restock_by_date.isoformat() if restock_by_date else None,
        "restock_timing_label": restock_timing_label,
        "days_of_supply": days_of_supply,
        "priority": priority,
        "daily_forecast": daily_forecast,
    }
