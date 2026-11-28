# AI development log

This log records the key AI-assisted design interactions for the assignment. The initial project directory was empty; decisions below were checked against the supplied assignment brief and the implementation.

1. **Prompt:** Read the assignment image and identify required deliverables.  
   **Result:** The brief requires purchase proof, fraud/reuse prevention, owner monitoring, documented assumptions, architecture with a diagram, test evidence, `.env.example`, a meaningful commit history, and a public repository link.
2. **Prompt:** Propose a simple PHP/MySQL proof-of-purchase flow.  
   **Decision:** Use unique codes inside boxes instead of requiring receipt uploads; this matches the physical boxed-product context and avoids collecting customer purchase images.
3. **Prompt:** Design the tables and prevent two customers redeeming one code concurrently.  
   **Decision:** Keep only a SHA-256 code hash; use a unique index and `SELECT ... FOR UPDATE` within a transaction that also writes the ledger and updates the points balance.
4. **Prompt:** Add an initial owner setup without a committed default password.  
   **Decision:** Allow setup only while no admin exists, require a 12-character password, and hash it with PHP's password API.
5. **Prompt:** Review the proposed code-generation workflow for leakage.  
   **Issue found:** Persisting plaintext generated codes would expose codes if the database were copied.  
   **Fix:** Persist only hashes and display the generated plaintext once in the post-generation session.
6. **Prompt:** Review code-entry fraud controls.  
   **Issue found:** Random one-time codes alone do not prevent repeated guessing against the redemption form.  
   **Fix:** Generate 64-bit random code suffixes and limit each signed-in account to 10 attempts per hour.
7. **Prompt:** Review reward redemption for balance and inventory races.  
   **Issue found:** Separate, unlocked balance and stock updates could permit overspending or overselling under concurrent requests.  
   **Fix:** Lock the user's balance and reward row and commit the balance, stock, and ledger changes together.
8. **Prompt:** Prepare a run guide and test plan without claiming unavailable test results.  
   **Decision:** Document XAMPP/phpMyAdmin setup and mark database-dependent manual checks as not run until a local MySQL service is available.

The code was syntax-checked with PHP CLI after implementation. See `README.md` for current validation results and manual test steps.
