"""
Train one RandomForestRegressor per ingredient using continuous daily consumption.
Run: python train.py

Uses progressive daily/weekly baselines until 14 daily records exist, then trains
RandomForestRegressor models and reports chronological 80/20 MAE/RMSE/R2 once
20+ usable lag rows (27+ days) are available.
"""
import json
import pandas as pd
from db import connect
from forecasting import MODEL_DIR, build_daily_series, train_ingredient_bundle


def main():
    MODEL_DIR.mkdir(exist_ok=True)
    conn = connect()
    try:
        ingredients = pd.read_sql(
            "SELECT id, name FROM ingredients WHERE active=1 ORDER BY name",
            conn,
        )
        data = pd.read_sql(
            """SELECT ingredient_id, consumption_date, quantity
               FROM daily_consumption
               ORDER BY ingredient_id, consumption_date""",
            conn,
        )
    finally:
        conn.close()

    reports = []
    for _, ing in ingredients.iterrows():
        ingredient_id = int(ing["id"])
        group = data[data["ingredient_id"] == ingredient_id]
        daily_df = build_daily_series(group)
        report = train_ingredient_bundle(ingredient_id, daily_df)
        report["ingredient"] = ing["name"]
        reports.append(report)

    (MODEL_DIR / "training_report.json").write_text(json.dumps(reports, indent=2))
    print(json.dumps(reports, indent=2))


if __name__ == "__main__":
    main()
