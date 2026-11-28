# BoxPoints — Customer Loyalty Rewards

A PHP and MySQL web app for a factory loyalty program. Customers register, redeem a unique code inside a product box, earn points, and claim stocked rewards. The owner creates products, generates one-use codes, manages rewards, and reviews activity.

## Requirements

- XAMPP with PHP 8.1+ and MySQL/MariaDB (InnoDB)
- PHP PDO MySQL extension enabled
- Git (for the GitHub submission)

## Run locally with XAMPP

1. Put this folder at `C:\xampp\htdocs\Customer_Loyalty_System`.
2. Start **Apache** and **MySQL** from the XAMPP Control Panel.
3. Open `http://localhost/phpmyadmin`.
4. Select **Import**, choose this project's `database.sql`, and run it. The script creates/uses `customer_loyalty_db`, its tables, a sample product, and a sample reward. It is safe to import again; it does not delete existing records.
5. Copy `.env.example` to `.env` in the project folder. For a standard local XAMPP installation, the example values work with the default `root` account and blank password. If MySQL has a password or a different port, edit `DB_PASSWORD` or `DB_PORT` in `.env`. Never commit `.env`.
6. Visit `http://localhost/Customer_Loyalty_System/`.
7. Choose **First-time owner setup**. Create the first administrator using a unique password of at least 12 characters. The setup page closes once an administrator exists.
8. Sign in as owner. Add your actual products, generate batches of box codes, and copy/print the codes immediately; the plaintext codes are shown only once. Insert one code in each corresponding product box. Add the rewards and stock your factory will fulfill.
9. Create a customer account in another browser/private window. Enter one of the printed codes, verify that points appear, then claim an available reward.

The starter database includes `SAMPLE-001` and a sample reward. Generated codes are required for points; the sample product has no pre-generated codes.

## Database tables

| Table | Purpose |
|---|---|
| `users` | Customer/admin accounts and current point balance |
| `products` | Product catalog |
| `reward_codes` | Hashed one-use box codes and redemption details |
| `points_ledger` | Auditable point credits and debits |
| `rewards` | Reward catalog, cost, and available stock |
| `reward_redemptions` | Record of each customer reward claim |
| `code_attempts` | Hourly per-customer code-attempt limit |

See [ARCHITECTURE.md](./ARCHITECTURE.md) for relationships and transaction flow and [ASSUMPTIONS.md](./ASSUMPTIONS.md) for the decisions made where the brief was open-ended.

## Tests and current results

The reproducible manual test plan and current outcomes are in [tests/manual-test-plan.md](./tests/manual-test-plan.md).

## GitHub submission

Create a **public** repository on GitHub (for example `customer-loyalty-system`), then from PowerShell in this project folder run:

```powershell
git init
git add .
git status
git commit -m "Build customer loyalty rewards system"
git branch -M main
git remote add origin https://github.com/YOUR-USERNAME/customer-loyalty-system.git
git push -u origin main
```

Replace `YOUR-USERNAME` with your GitHub username. Verify the repository visibility is **Public** and that `README.md`, `ASSUMPTIONS.md`, `AI_LOG.md`, `ARCHITECTURE.md`, tests/manual plan, and `.env.example` are visible. `.env` is ignored; never add real passwords or keys to GitHub. Make regular, meaningful commits as you develop rather than putting the entire project into one final commit.

For hosting, choose a PHP/MySQL host, upload the app, import `database.sql`, configure environment values, and enable HTTPS. Add the deployed URL to this README when available.

## Security notes

Passwords use PHP's password hashing. Database queries use PDO prepared statements. Forms use CSRF tokens, output is escaped, generated codes are stored as hashes, and code/reward claims use transactions and row locks. This is an assignment-ready starter, not a substitute for production security review, monitoring, backups, or HTTPS.
