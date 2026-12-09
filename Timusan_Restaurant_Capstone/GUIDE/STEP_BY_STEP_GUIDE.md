# Step-by-Step Development Guide
## Timusan Restaurant POS, Inventory, and Random Forest Forecasting

This guide assumes Windows 10/11, VS Code, and XAMPP.

---

## PART A — Install and prepare the tools

### Step 1: Install XAMPP
1. Install XAMPP from the official Apache Friends website.
2. Open XAMPP Control Panel.
3. Start **Apache** and **MySQL**.
4. If either service fails, resolve the port conflict before continuing.

### Step 2: Install VS Code and Python
1. Install Visual Studio Code.
2. Install Python 3.11 or a compatible supported Python version.
3. During Python installation, enable the option to add Python to PATH.
4. Open Command Prompt and run:
   `python --version`
   `pip --version`

### Step 3: Place the PHP project
1. Extract this ZIP.
2. Copy the `restaurant_pos` folder into `C:\\xampp\\htdocs\\`.
3. The path should become `C:\\xampp\\htdocs\\restaurant_pos`.
4. Open that folder in VS Code.

If you leave the project in its current nested location instead, its URL must include
the parent folders: `http://localhost/Timusan_Restaurant_Capstone_Starter/Timusan_Restaurant_Capstone/restaurant_pos/`.

### Step 4: Create the database
1. Open `http://localhost/phpmyadmin`.
2. Choose the **Import** tab.
3. Select `database/schema.sql` from this package.
4. Click **Import** / **Go**.
5. Confirm that database `timusan_pos` exists.
6. If updating an existing database, import `database/add_order_item_notes.sql` once for legacy item notes, `database/add_order_level_note.sql` once for the whole-order note, `database/add_table_layout.sql` once for the restaurant's table layout, `database/add_bill_request.sql` once for waiter bill requests, `database/add_order_batches.sql` once for additional-order kitchen batches, `database/add_ml_weekly_forecast.sql` once for 7-day ML forecasts, and `database/add_order_cancellation.sql` once for order cancellation/void tracking. New installations already get these features from `database/schema.sql`.

### Step 5: Check the PHP database connection
Open `restaurant_pos/includes/db.php`.
- Default XAMPP username: `root`
- Default XAMPP password: blank
- Database name: `timusan_pos`

If your local MySQL credentials differ, update those values.

### Step 6: Create the first admin account
1. If it is not already present, copy `database/create_admin.php` into `restaurant_pos/setup/create_admin.php` (create the `setup` folder).
2. With the project in its current nested location, visit `http://localhost/Timusan_Restaurant_Capstone_Starter/Timusan_Restaurant_Capstone/restaurant_pos/setup/create_admin.php`. If you copied `restaurant_pos` directly into `htdocs`, visit `http://localhost/restaurant_pos/setup/create_admin.php`.
3. The initial account is:
   - Username: `admin`
   - Password: `Admin123!`
4. Log in at `http://localhost/Timusan_Restaurant_Capstone_Starter/Timusan_Restaurant_Capstone/restaurant_pos/login.php` (or `http://localhost/restaurant_pos/login.php` if you copied it directly into `htdocs`).
5. `restaurant_pos/setup/create_admin.php` automatically disables itself once any administrator account exists. Still, delete it before any public/production deployment and change the default password via **System Setup → Team Access → Change my password**.

---

## PART B — Configure the restaurant

### Step 7: Add users
1. Log in as admin.
2. On the dashboard, open **Team access** under Team &amp; setup, or open **System Setup** and choose its **Team access** section.
3. Create accounts for waiters, cashiers, and inventory staff.
4. Use unique usernames and strong passwords. You can also update staff roles, enable/disable accounts, reset staff passwords, or change your own password in **Team Access**.
5. Review sensitive actions (logins, order cancellations/voids, payments, inventory changes, setup edits, and ML runs/resets) anytime in **System Setup → Audit Log**.

### Step 8: Add menu products
1. In System Setup, open the **Menu product** section and add each restaurant menu item.
2. Enter the actual selling price and select its menu category.
3. Use the same category names to keep menu sections organized for staff.
4. Review saved products separately in **Catalog**, where you can also edit product prices, categories, or mark items as **Sold out** (unavailable on Waiter POS).
5. Do not use the sample products as real restaurant data.

### Step 9: Add ingredients
1. In **System Setup**, open **Ingredients**. Use the same form to add one ingredient or add rows to enter several at once.
2. Add each unique ingredient only once. Reuse the same ingredient entry across products rather than creating duplicates.
3. Choose a consistent unit: kg, g, L, ml, pcs, etc. Enter the physically verified opening stock and reorder level using that same unit.
4. Review stock and edit ingredient details in the separate **Stock** section. Change current stock from **Inventory** so the movement is recorded. Changing the unit does not convert stock or recipe quantities.

IMPORTANT: Do not mix units for the same ingredient. Convert recipe quantities to the ingredient's base unit. Example: if chicken stock is recorded in kg, recipes must also use kg.

### Step 10: Create recipes
1. In **System Setup**, open **Recipe order**, select **Ingredients Image Uploader**, choose a product, and upload a clear photo or screenshot of its ingredient list (JPG, PNG, or WebP, up to 8 MB). This uses the locally installed Tesseract OCR engine and PHP GD image processing; install Tesseract OCR 5, enable the GD extension in XAMPP PHP, and restart Apache. If needed, set `TESSERACT_PATH` to the full path of `tesseract.exe` before starting Apache.
2. Review the recognized text and the ingredient/unit/quantity preview; correct new ingredient names, units, or quantities if OCR misread them. Ingredients missing from inventory will be created with zero stock and zero reorder level; enter actual stock in **Inventory** after saving. Existing ingredient names must use the same unit.
3. Click **Confirm and Save Recipe** only after checking every quantity per serving. OCR can misread text and does not identify ingredients from a photo of prepared food. If lines are unreadable, upload a clearer image.
4. You can also create or edit recipes directly without OCR using the **Manual recipe editor** below the uploader, and review which menu items still lack recipes in **Saved recipes & missing recipes**.
5. Repeat for each product. Ask kitchen personnel to validate recipe quantities and include all ingredients that materially affect stock tracking.

---

## PART C — Test the POS and inventory workflow

### Step 11: Test waiter ordering
1. Log in using a waiter account.
2. Waiters open directly into the POS ordering screen; **Dashboard** remains available in the navigation for their order counts.
3. Use the category tabs to find menu items and tap each item to add it to the ticket.
4. Choose an available table, an occupied table (to add items to that table's active order), or Takeout. The selector shows table capacity and availability; occupied tables with an active order can be selected to append an additional round to the same bill.
5. Table groups are R1-R5 (maximum 4), R6-R9 (6-8), A1-A4 (maximum 2), and A5-A7 (6-9). CB1 and CB2 each support a whole-room booking for up to 21, or three separate 7-person sections named CB1-1 to CB1-3 and CB2-1 to CB2-3. Booking a whole room blocks its sections; booking a section blocks the whole room and that same section, but leaves its other sections available.
6. Enter quantities and add one whole-order customization note (for example, “all dishes well done” or “less spicy”).
7. Submit the order. The waiter stays on the waiter screen; cashier staff can see it in **Order Awaiting Payment**.
8. Waiters see their own recent orders, not other waiters' orders.
9. From **Recent Orders**, click **Request bill** for a submitted order. The cashier will see the request highlighted in the payment queue.

### Step 12: Test cashier payment
1. Log in as cashier.
2. The cashier-specific dashboard shows orders awaiting payment and today's sales.
3. Open **Order Awaiting Payment**. Requested bills are prioritized and marked in the queue. Open **Table Availability** separately to see available, occupied, and partially occupied conference rooms; refresh the page to update the board.
4. Review each submitted order, its rounds/batches, cooking notes, and unified running total. If a waiter added items to an occupied table, click **Print addition #N to kitchen** to print only the new items for the kitchen.
5. Click **Print requested bill** (or **Print running bill** if no request was made). The printout consolidates all initial and additional items into one running bill. Printing does not record payment or mark the order paid.
6. Click **Kitchen ticket** and select the kitchen printer in the browser print dialog.
7. Enter an amount received equal to or greater than the bill and choose the payment method.
8. Click **Record payment**. After the payment is saved, the paid receipt opens and the browser print dialog starts. The receipt shows the amount received and change. Its table or section becomes available again if it has no other open orders.
9. Select the bill printer in the browser print dialog, print the receipt, then return to the cashier page. **Recent Orders** shows the day's completed orders and payment details to cashier staff, including their date and time, amount received, and change. Administrators can use the **From** and **To** date/time fields to review transactions from another period; the report includes all matching orders, not only the latest 20.
10. Install/configure both printers in Windows. The website opens the browser print dialog but cannot silently select a specific physical printer; choose the bill printer there or configure it as the browser's default printer.
11. To cancel an **unpaid** order (admin or cashier), enter a reason in its card on **Order Awaiting Payment** and click **Cancel order** (frees the table). To void an **already-paid** order (admin only), open **Recent Orders**, enter a void reason, and click **Void**—this reverses the order's `sale_deduction` stock movements (`reversal`) and subtracts its `daily_consumption`.

For an existing database, run `database/add_payment_history_index.sql` once to index payment timestamps for date/time history searches. New installations include the index in `database/schema.sql`.

### Step 13: Verify inventory deduction
1. Before paying, record the current stock of the recipe ingredients.
2. Pay the test order.
3. Open Inventory.
4. Confirm stock decreased by recipe quantity × ordered quantity.
5. Confirm a sale_deduction movement was recorded.
6. Confirm daily_consumption was updated.

The starter deducts stock at payment. For a production workflow, decide whether deduction should occur at kitchen confirmation instead, and ensure canceled orders and refunds reverse the correct quantities.

### Step 14: Test stock-in and adjustments
1. Log in as inventory staff.
2. The inventory dashboard shows stock health, movement counts, and prediction shortcuts; user and system setup remain admin-only.
3. Open Inventory.
4. Record a stock-in transaction.
5. Confirm the quantity increases.
6. Test **Adjustment (+)**, **Adjustment (-)**, and **Waste (-)** movements (deductions cannot reduce stock below zero).
7. Check the movement history and use the built-in **Unit converter** (`ml` ↔ `L`, `g` ↔ `kg`, etc.) before entering quantities.

---

## PART D — Set up machine learning

### Step 15: Create Python environment
Open a terminal in the `machine_learning` folder and run:

Windows PowerShell:
```powershell
python -m venv .venv
.venv\\Scripts\\Activate.ps1
pip install -r requirements.txt
```

If PowerShell blocks activation, use Command Prompt:
```bat
.venv\\Scripts\\activate.bat
pip install -r requirements.txt
```

### Step 16: Configure database access
The ML service uses the same MySQL database.
Default settings match a standard local XAMPP setup:
- host: 127.0.0.1
- user: root
- password: blank
- database: timusan_pos

If needed, set environment variables in the terminal before running Python. See `machine_learning/README.md`.

### Step 17: Collect real daily records
1. Use the POS consistently.
2. Make sure each sold menu product has a complete recipe.
3. Record stock adjustments, waste, and spoilage separately.
4. Review daily consumption totals for errors.
5. Collect enough representative observations before making research claims.

The initial starter only records recipe-based consumption from paid orders. It does not automatically record every non-sale usage or physical wastage.

### Step 18: Train Random Forest
In the `machine_learning` terminal:
```powershell
python train.py
```
The script:
- Reads daily ingredient consumption from MySQL and builds a continuous daily date grid (filling zero-sales days as `0`).
- Creates day/month/weekend and lag features (`lag_1`, `lag_7`, `rolling_7`).
- Uses progressive daily/weekly baselines on Days 0–13, then trains a Random Forest regression model per ingredient from Day 14 onward (with chronological 80/20 MAE, RMSE, and R² reporting once 20+ usable lag rows exist).
- Saves model files under `machine_learning/models/`.

Clicking **Run predictions** on the website also auto-retrains models whenever new daily sales data arrives.

### Step 19: Start Flask API
In the same folder:
```powershell
python app.py
```
Keep this terminal open, or run `start_ml_background.bat` inside `machine_learning/` to run it silently in the background with auto-restart (`stop_ml_background.bat` stops it, and `install_ml_startup_task.bat` registers it at Windows sign-in).
Visit `http://127.0.0.1:5000/health`.
You should see a JSON response with status `ok`.

### Step 20: Run predictions from the website
1. Log in as admin or inventory staff.
2. Open **Predictions**.
3. Click **Run predictions** (administrators also have **Stop training**, **Restart**, and **Reset** controls).
4. The website calls Flask.
5. The prediction service forecasts **tomorrow and the next 7 days** for every active ingredient (starting from Day 0/Day 1 baselines and upgrading automatically to Random Forest as daily sales accumulate).
6. It projects daily stock levels across the week, identifies **when to restock** (when stock reaches `reorder_level`), and calculates the 7-day recommended restock quantity.
7. It saves prediction history in MySQL.

---

## PART E — Testing and thesis evaluation

### Step 21: Functional testing
Test each role and each workflow:
- Login/logout and access restrictions.
- Waiter order submission.
- Cashier order visibility.
- Payment validation and change.
- Receipt/payment record.
- Recipe-based stock deduction.
- Stock-in, adjustment, waste.
- Low-stock status.
- ML API health and prediction.
- Database records and reports.

### Step 22: ML evaluation
Use:
- MAE: average absolute prediction error.
- RMSE: penalizes larger errors more strongly.
- R²: explanatory fit metric; do not rely on it alone.

Compare Random Forest with a simple baseline such as the mean consumption for the same weekday. Use chronological testing so future data never leaks into training.

### Step 23: User acceptance testing
Ask intended users to perform realistic tasks:
- Waiters submit an order.
- Cashiers process a bill.
- Inventory staff record stock-in.
- Admin reviews reports and prediction recommendations.

Collect feedback using a consistent evaluation questionnaire approved by your adviser or institution.

---

## PART F — Important improvements before real deployment

This starter is for local learning and capstone development. Before real operational use, add:
1. CSRF protection and stronger input validation.
2. Password change and account reset workflows.
3. Audit logging for all sensitive actions.
4. Proper refund, void, and cancellation reversal logic.
5. Kitchen order status and deduction timing policy.
6. Purchase orders and supplier lead times.
7. Date-grid handling for missing consumption days.
8. Model versioning and prediction evaluation history.
9. Automated backups and secure deployment with HTTPS.
10. Printer/receipt integration and concurrency testing.

---

## Troubleshooting

**Apache/MySQL will not start:** Check port conflicts, commonly ports 80/443 for Apache and 3306 for MySQL.

**Database connection failed:** Confirm MySQL is running, schema imported, and credentials in `restaurant_pos/includes/db.php` and ML environment variables match.

**Flask prediction service unavailable:** Start `python app.py` in the machine_learning folder and check `/health`.

**No model available:** Run `python train.py` after sufficient daily consumption data has been collected.

**Ingredient stock did not change:** Confirm the product has recipe rows and the order was successfully paid.

**Prediction page is empty:** The model may not have enough observations for an ingredient. Review `machine_learning/models/training_report.json`.

