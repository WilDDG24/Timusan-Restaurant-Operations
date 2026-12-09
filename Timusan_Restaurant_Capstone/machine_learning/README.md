# Machine Learning service

## Setup
Create and activate a Python virtual environment, then install:
```bash
python -m venv .venv
# Windows:
.venv\Scripts\activate
pip install -r requirements.txt
```

Set DB environment variables if your MySQL credentials differ from XAMPP defaults:
```powershell
$env:DB_HOST="127.0.0.1"
$env:DB_USER="root"
$env:DB_PASSWORD=""
$env:DB_NAME="timusan_pos"
```

## Progressive Daily Learning & Training
The service works from **Day 0 / Day 1** onward using a continuous daily date grid (zero-sales days are filled as `0.0`) and automatically upgrades as more daily sales arrive:
- **Day 0:** Monitors `current_stock` against `reorder_level`.
- **Days 1–6:** Adaptive daily consumption average (learns from each day's paid POS orders).
- **Days 7–13:** Weekly rolling + same-weekday lag blend (`rolling_7`, `lag_7`, `lag_1`).
- **Days 14–26:** Warm-up `RandomForestRegressor` (auto-trained when new dates arrive).
- **Days 27+ (20+ usable lag rows):** Full `RandomForestRegressor` with chronological 80/20 MAE/RMSE/R² evaluation.

Manual training & evaluation report (`models/training_report.json`):
```bash
python train.py
```

## Start API
```bash
python app.py
```
Check `http://127.0.0.1:5000/health`.

The PHP page `predictions.php` calls `POST /predict-all/start` (plus `/status`, `/stop`, `/reset`), which automatically refreshes models for any ingredient with new daily sales and forecasts **both tomorrow and the next 7 days** (including when stock will hit `reorder_level`).

Note: On `predictions.php`, **Stop training**, **Restart**, and **Reset** are restricted to **`admin`** accounts only (`inventory` staff can still run and view forecasts).

## Run in background (Windows)
To avoid leaving a terminal window open during restaurant operations:
- **Start silently (auto-restarts if exited):** double-click or run `start_ml_background.bat`.
- **Stop cleanly:** run `stop_ml_background.bat`.
- **Auto-start at Windows sign-in:** run `install_ml_startup_task.bat` (creates Task Scheduler entry `TimusanMLService`; remove anytime with `schtasks /Delete /TN "TimusanMLService" /F`).
- **Logs:** written to `machine_learning/logs/ml_service.log`.

## Important modelling notes
- `daily_consumption` is populated by paid POS orders in `cashier.php`.
- The 7-day forecast predicts Day +1 through Day +7 recursively and recommends both minimum tomorrow restock and full-week restock (`week_forecast + reorder_level - current_stock`).
- Compare Random Forest against a baseline model on real held-out data before making thesis accuracy claims, and add supplier lead time, pack sizes, and spoilage rules as needed.
