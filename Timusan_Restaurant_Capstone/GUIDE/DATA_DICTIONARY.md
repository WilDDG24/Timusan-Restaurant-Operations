# Core Data Dictionary

| Table | Important fields | Meaning |
|---|---|---|
| users | id, username, password_hash, role_id | System accounts |
| roles | id, role_name | admin, waiter, cashier, inventory |
| products | id, name, price | Sellable menu items |
| dining_tables | id, table_name, table_group, min_capacity, max_capacity, parent_table_id, is_bookable, status | Table layout and conference-room sections; current availability is derived from open/submitted orders |
| orders | id, table_id, waiter_id, status, total, order_note, bill_requested, bill_requested_at, cancelled_at, cancelled_by, cancel_reason | Customer order header, initial order note, waiter bill-request state, and cancellation/void metadata |
| order_batches | id, order_id, batch_number, waiter_id, batch_note, kitchen_printed, kitchen_printed_at | Individual order rounds (initial order and additional orders) grouped under one table order |
| order_items | order_id, batch_id, product_id, quantity, item_note, unit_price, line_total | Products in an order and batch; item_note is retained for older orders |
| payments | id, order_id, amount_received, change_amount, payment_method, cashier_id, paid_at | Permanent payment transaction record with timestamp, received amount, change, method, and cashier |
| ingredients | id, name, unit, current_stock, reorder_level | Tracked ingredients |
| recipes | product_id, ingredient_id, quantity_per_serving | Ingredient use per menu serving |
| inventory_movements | ingredient_id, movement_type, quantity_change | Stock movement ledger |
| daily_consumption | ingredient_id, consumption_date, quantity | Daily target history for ML |
| ml_predictions | ingredient_id, prediction_date, predicted_consumption, predicted_week_consumption, recommended_week_restock, restock_by_date, learning_stage | Daily and 7-day forecast history and restock timing |
| audit_logs | user_id, action, details | Audit trail of logins, orders, payments, cancellations/voids, inventory movements, setup edits, and ML actions |

## Inventory unit rule
Each ingredient must use one consistent base unit. If Chicken is stored in kilograms, recipe quantities and stock movement quantities must also be kilograms.

## ML target
`daily_consumption.quantity` is the target variable in the initial forecasting implementation. It currently reflects recipe-based ingredient deductions from paid orders, not a direct physical measurement of all ingredient usage.
