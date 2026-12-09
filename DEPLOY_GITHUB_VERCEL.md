# Deploying Timusan Restaurant POS Online (GitHub + Vercel + Cloud MySQL + ML Host)

> **Important Note on Recipe OCR:** Vercel serverless PHP cannot run local `tesseract.exe`. When hosted online on Vercel, use **System Setup → Recipe Order → Manual recipe editor** (OCR continues to work when running locally on XAMPP).

---

## Step 1: Push Your Code to GitHub
1. Create a new repository on [github.com](https://github.com/new) (e.g., `timusan-restaurant-pos`). Keep it **private** if you prefer, and do **not** initialize with a README (we already have files locally).
2. Open PowerShell in `C:\xampp\htdocs\Timusan_Restaurant_Capstone_Starter` and run:
   ```powershell
   git add .
   git commit -m "Prepare Timusan Restaurant POS and ML service for online deployment"
   git branch -M main
   git remote add origin https://github.com/<YOUR-USERNAME>/<YOUR-REPO>.git
   git push -u origin main
   ```
   *(`.gitignore` already excludes `.venv/`, `__pycache__/`, `.vscode/`, logs, and local `.joblib` files.)*

---

## Step 2: Set Up a Cloud MySQL Database
1. Create a free/starter MySQL database on **Railway**, **Aiven**, or **TiDB Cloud**.
2. Copy your connection details: `DB_HOST`, `DB_PORT`, `DB_NAME`, `DB_USER`, `DB_PASSWORD`.
3. Import `Timusan_Restaurant_Capstone/database/schema.sql` into that database (via MySQL client, phpMyAdmin, or TablePlus/DBeaver).

---

## Step 3: Deploy the Python ML API (Render or Railway)
Because Vercel serverless functions are ephemeral, host `machine_learning/` on **Render** or **Railway**:
1. Connect the same GitHub repo.
2. Set **Root Directory** to `Timusan_Restaurant_Capstone/machine_learning`.
3. **Build Command:** `pip install -r requirements.txt`
4. **Start Command:** `gunicorn --bind 0.0.0.0:$PORT --workers 1 --threads 4 app:app` (also defined in `Procfile`).
5. Add Environment Variables:
   - `DB_HOST`
   - `DB_PORT`
   - `DB_NAME`
   - `DB_USER`
   - `DB_PASSWORD`
   - `DB_SSL=1` *(only if your cloud MySQL requires TLS)*
6. Deploy and copy the public URL (e.g., `https://timusan-ml.onrender.com`), then verify `https://<your-ml-url>/health`.

---

## Step 4: Deploy the PHP Website on Vercel
1. Go to [vercel.com/new](https://vercel.com/new) and import your GitHub repository (`vercel.json` is already configured at the repository root).
2. In **Environment Variables**, add:
   - `DB_HOST` = `<your-cloud-mysql-host>`
   - `DB_PORT` = `<your-cloud-mysql-port>`
   - `DB_NAME` = `<your-cloud-mysql-db>`
   - `DB_USER` = `<your-cloud-mysql-user>`
   - `DB_PASSWORD` = `<your-cloud-mysql-password>`
   - `DB_SSL` = `1` *(if your cloud MySQL requires TLS)*
   - `DB_SESSIONS` = `1` *(auto-enabled on Vercel via `VERCEL`, stores PHP sessions in `php_sessions` table)*
   - `ML_API_URL` = `https://<your-ml-url>` *(from Step 3, no trailing slash)*
3. Click **Deploy**.

---

## Step 5: Create the First Admin Account & Secure It
1. Visit `https://<your-vercel-domain>/setup/create_admin.php` once.
2. Sign in at `https://<your-vercel-domain>/login.php` using `admin` / `Admin123!`.
3. Immediately go to **System Setup → Team Access → Change my password** and set a strong password. *(After the first admin is created, `setup/create_admin.php` automatically blocks any further use with HTTP 403.)*
