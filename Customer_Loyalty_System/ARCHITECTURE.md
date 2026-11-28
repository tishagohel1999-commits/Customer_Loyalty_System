# Architecture

## Stack and rationale

- **PHP 8.1+** renders pages and handles form submissions without a framework, keeping the project straightforward to run in XAMPP.
- **MySQL/MariaDB** stores accounts, products, hashed box codes, point transactions, rewards, and claims. InnoDB transactions protect balance and stock changes.
- **PDO** provides prepared statements and explicit transaction boundaries.
- **HTML/CSS** provide a responsive server-rendered customer and owner interface.

## Data model

- `users`: customer/admin identities and current points balance.
- `products`: factory products that can have codes inserted in their boxes.
- `reward_codes`: one-time code hashes, point value, product, and redemption owner/time.
- `points_ledger`: auditable credits and debits; code credits have a unique code reference.
- `rewards`: catalog, points cost, and available stock.
- `reward_redemptions`: customer reward claims.
- `code_attempts`: per-customer attempt history used for hourly throttling.

## Main flow

```text
Owner -> Admin dashboard -> Product -> Generate random box codes -> Print/insert into boxes
Customer -> Register/sign in -> Submit code -> hash lookup + row lock
                                                    |
                             single transaction: mark used + add points + ledger entry
Customer -> Claim reward -> single transaction: deduct points + decrement stock + ledger entry
Admin -> Dashboard -> customer balances + code claims + reward claims + totals
```

The app stores only a hash of each generated code. Product codes are displayed once after generation, so the owner must save them for packaging at that time.
