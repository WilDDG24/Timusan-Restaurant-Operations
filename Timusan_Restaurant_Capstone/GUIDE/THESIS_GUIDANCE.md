# Thesis Guidance and Research Decisions

## Suggested system objective
Develop and evaluate an integrated web-based restaurant POS and inventory management system with a Random Forest regression component that forecasts daily ingredient consumption and supports restocking decisions.

## Possible specific objectives
1. Develop role-based order entry and cashier transaction processing.
2. Develop ingredient, recipe, and inventory movement management.
3. Integrate POS sales with recipe-based ingredient consumption records.
4. Develop a Random Forest regression model for next-day ingredient consumption forecasting.
5. Evaluate forecasting performance using MAE, RMSE, and R² where appropriate.
6. Evaluate system functionality and usability with intended restaurant users.

## Define the ML problem precisely
- Unit of prediction: ingredient × day.
- Prediction horizon: next calendar day.
- Target: daily ingredient consumption quantity in the ingredient's base unit.
- Model: RandomForestRegressor.
- Initial features: day of week, month, weekend indicator, lag-1 consumption, lag-7 consumption, rolling 7-day mean.
- Evaluation: chronological holdout, not random shuffling.
- Baseline: weekday average or recent rolling mean.

## Research integrity
- Separate actual restaurant records from demo/test records.
- Record where data came from and how it was cleaned.
- Do not claim the model is accurate before evaluating it on held-out real data.
- Report limitations, including sparse history, recipe variation, waste, stock adjustments, holidays, and supplier lead time.
- Get permission from the restaurant before collecting or using operational data. Avoid collecting customer personal information unless required and approved.

## Recommendation logic
The starter uses:
target_stock = predicted_consumption + reorder_level
recommended_restock = max(0, target_stock - current_stock)

This is an initial rule, not a complete procurement optimizer. A more realistic formula may include:
- demand during supplier lead time
- safety stock
- existing on-order quantity
- minimum supplier order quantity / pack size
- shelf life and spoilage
- storage capacity and budget

## Suggested limitations statement
The model's forecasts depend on the availability, accuracy, and representativeness of historical consumption records. Recipe-based deductions estimate expected usage and may differ from physical consumption due to preparation variation, waste, spoilage, and unrecorded stock movements. The system provides recommendations for staff review and does not automatically place supplier orders.
