TIMUSAN RESTAURANT POS + INVENTORY + RANDOM FOREST STARTER
==========================================================

This is a runnable starter/MVP project, not a finished production deployment.
It includes:
- PHP + MySQL restaurant website
- Login and role-based access (admin, waiter, cashier, inventory)
- Menu/product and ingredient setup
- Recipe mapping (ingredient quantity per menu item)
- Waiter order creation
- Cashier payment and receipt confirmation
- Inventory stock-in / adjustment
- Automatic recipe-based ingredient deduction when an order is PAID
- Daily ingredient consumption history
- Python Flask API with RandomForestRegressor training/prediction
- Step-by-step setup and thesis/data collection guide

IMPORTANT
---------
1. The ML model needs real historical data. It will not be meaningful on day one.
2. The included demo records are for software testing only. Do not report them as real restaurant data.
3. Inventory deduction happens when an order is marked PAID in this starter. A production restaurant may prefer deduction when kitchen preparation is confirmed; document and implement one consistent policy.
4. This is a learning prototype. Before real use, add HTTPS, stronger deployment security, backups, CSRF protection, audit review, printer integration, and user acceptance testing.
5. Change the default database credentials and passwords before deployment.

QUICK START
-----------
See GUIDE/STEP_BY_STEP_GUIDE.md.

Folder layout:
- restaurant_pos/       PHP application; put this folder under XAMPP htdocs
- machine_learning/     Flask + scikit-learn service
- database/             SQL schema and demo seed
- GUIDE/                step-by-step instructions, data dictionary, thesis notes
