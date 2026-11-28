# Manual test plan and results

Run the app at `http://localhost/Customer_Loyalty_System/` with XAMPP Apache and MySQL started. Use separate browser sessions for the owner and customer checks. For the duplicate-code test, use one of the codes just generated in the owner dashboard.

| Test | Expected result | Current result |
|---|---|---|
| Import `database.sql` into an empty MySQL instance | `customer_loyalty_db`, seven tables, sample product, and sample reward are created | **Passed** — imported into the local XAMPP database; all seven tables and starter rows verified |
| Load the home page through Apache | Home page renders without a PHP/database error | **Passed** — HTTP 200 on local XAMPP Apache |
| PHP syntax check | Every PHP file parses without errors | **Passed** — `php -l` on all project PHP files |
| First owner setup, then revisit setup | First admin is created; further setup is blocked | Not run end-to-end |
| Register two customers and sign in; try a duplicate email | Both accounts work; duplicate email is rejected | Not run end-to-end |
| Generate a code, redeem it, and submit it a second time | First submission adds points once; reuse is rejected | Not run end-to-end |
| Submit an invalid code 11 times within an hour | Further attempts are throttled | Not run end-to-end |
| Claim a reward with enough points and stock | Points and stock each decrease once and the claim is recorded | Not run end-to-end |
| Attempt a reward claim with insufficient balance or zero stock | Claim is rejected and no balance/stock changes | Not run end-to-end |
| Open the owner dashboard as a customer | Access is denied | Not run end-to-end |

End-to-end cases remain for a user to verify in the browser after the owner creates their account and business-specific products/rewards. Do not use real customer data for test accounts.
