<?php
declare(strict_types=1);

ini_set('session.use_strict_mode', '1');
$isHttps = isset($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off';
session_set_cookie_params([
    'httponly' => true,
    'secure' => $isHttps,
    'samesite' => 'Lax',
    'path' => '/',
]);
session_start();
require __DIR__ . DIRECTORY_SEPARATOR . 'config.php';
require __DIR__ . DIRECTORY_SEPARATOR . 'includes' . DIRECTORY_SEPARATOR . 'functions.php';

header('X-Content-Type-Options: nosniff');
header('X-Frame-Options: DENY');
header('Referrer-Policy: same-origin');

$page = is_string($_GET['page'] ?? null) ? $_GET['page'] : 'home';
$user = currentUser();

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    verifyCsrf();
    $action = postString('action');

    if ($action === 'setup_admin') {
        $name = postString('name');
        $email = strtolower(postString('email'));
        $password = postRawString('password');
        $adminCount = (int) $pdo->query("SELECT COUNT(*) FROM users WHERE role = 'admin'")->fetchColumn();
        if ($adminCount > 0) {
            setFlash('error', 'An administrator account already exists.');
            redirect('login');
        }
        if ($name === '' || !filter_var($email, FILTER_VALIDATE_EMAIL) || strlen($password) < 12) {
            setFlash('error', 'Enter your name, a valid email, and a password of at least 12 characters.');
            redirect('setup');
        }
        $statement = $pdo->prepare(
            "INSERT INTO users (name, email, password_hash, role) VALUES (?, ?, ?, 'admin')"
        );
        try {
            $statement->execute([$name, $email, password_hash($password, PASSWORD_DEFAULT)]);
        } catch (PDOException $exception) {
            if ($exception->getCode() === '23000') {
                setFlash('error', 'That email address is already in use.');
                redirect('setup');
            }
            throw $exception;
        }
        setFlash('success', 'Administrator created. Please sign in.');
        redirect('login');
    }

    if ($action === 'register') {
        $name = postString('name');
        $email = strtolower(postString('email'));
        $password = postRawString('password');
        if ($name === '' || !filter_var($email, FILTER_VALIDATE_EMAIL) || strlen($password) < 10) {
            setFlash('error', 'Enter your name, a valid email, and a password of at least 10 characters.');
            redirect('register');
        }
        $statement = $pdo->prepare(
            "INSERT INTO users (name, email, password_hash) VALUES (?, ?, ?)"
        );
        try {
            $statement->execute([$name, $email, password_hash($password, PASSWORD_DEFAULT)]);
        } catch (PDOException $exception) {
            if ($exception->getCode() === '23000') {
                setFlash('error', 'That email address is already registered.');
                redirect('register');
            }
            throw $exception;
        }
        setFlash('success', 'Account created. You can now sign in.');
        redirect('login');
    }

    if ($action === 'login') {
        $email = strtolower(postString('email'));
        $statement = $pdo->prepare('SELECT id, name, email, password_hash, role, points_balance FROM users WHERE email = ?');
        $statement->execute([$email]);
        $account = $statement->fetch();
        if ($account && password_verify(postRawString('password'), $account['password_hash'])) {
            session_regenerate_id(true);
            unset($account['password_hash']);
            $_SESSION['user'] = $account;
            redirect('dashboard');
        }
        setFlash('error', 'Email or password is incorrect.');
        redirect('login');
    }

    if ($action === 'logout') {
        $_SESSION = [];
        session_regenerate_id(true);
        setFlash('success', 'You have signed out.');
        redirect('home');
    }

    if ($action === 'redeem_code') {
        $account = requireLogin();
        $code = strtoupper(preg_replace('/\s+/', '', postString('code')) ?? '');
        if (!preg_match('/^CL-[A-F0-9]{16}$/', $code)) {
            setFlash('error', 'Enter a valid code printed inside a product box.');
            redirect('dashboard');
        }

        $pdo->beginTransaction();
        try {
            $attempt = $pdo->prepare(
                'SELECT COUNT(*) FROM code_attempts WHERE user_id = ? AND created_at >= NOW() - INTERVAL 1 HOUR'
            );
            $pdo->prepare(
                'DELETE FROM code_attempts WHERE user_id = ? AND created_at < NOW() - INTERVAL 1 HOUR'
            )->execute([$account['id']]);
            $attempt->execute([$account['id']]);
            if ((int) $attempt->fetchColumn() >= 10) {
                $pdo->rollBack();
                setFlash('error', 'Too many code attempts. Try again in an hour.');
                redirect('dashboard');
            }
            $pdo->prepare('INSERT INTO code_attempts (user_id) VALUES (?)')->execute([$account['id']]);

            $lookup = $pdo->prepare('SELECT id, points, redeemed_by FROM reward_codes WHERE code_hash = ? FOR UPDATE');
            $lookup->execute([hash('sha256', $code)]);
            $rewardCode = $lookup->fetch();
            if (!$rewardCode || $rewardCode['redeemed_by'] !== null) {
                $pdo->commit();
                setFlash('error', 'That code is invalid or has already been used.');
                redirect('dashboard');
            }

            $pdo->prepare('UPDATE reward_codes SET redeemed_by = ?, redeemed_at = NOW() WHERE id = ?')
                ->execute([$account['id'], $rewardCode['id']]);
            $pdo->prepare('UPDATE users SET points_balance = points_balance + ? WHERE id = ?')
                ->execute([$rewardCode['points'], $account['id']]);
            $pdo->prepare(
                'INSERT INTO points_ledger (user_id, delta, reason, reward_code_id) VALUES (?, ?, ?, ?)'
            )->execute([$account['id'], $rewardCode['points'], 'Product purchase code', $rewardCode['id']]);
            $pdo->commit();

            $_SESSION['user']['points_balance'] = (int) $account['points_balance'] + (int) $rewardCode['points'];
            setFlash('success', 'Code accepted. ' . (int) $rewardCode['points'] . ' points were added.');
        } catch (Throwable $exception) {
            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            }
            throw $exception;
        }
        redirect('dashboard');
    }

    if ($action === 'claim_reward') {
        $account = requireLogin();
        $rewardId = filter_var($_POST['reward_id'] ?? null, FILTER_VALIDATE_INT);
        if (!$rewardId || $rewardId < 1) {
            setFlash('error', 'Choose a valid reward.');
            redirect('dashboard');
        }

        $pdo->beginTransaction();
        try {
            $balanceQuery = $pdo->prepare('SELECT points_balance FROM users WHERE id = ? FOR UPDATE');
            $balanceQuery->execute([$account['id']]);
            $balance = (int) $balanceQuery->fetchColumn();
            $rewardQuery = $pdo->prepare('SELECT id, name, points_cost, stock FROM rewards WHERE id = ? AND active = 1 FOR UPDATE');
            $rewardQuery->execute([$rewardId]);
            $reward = $rewardQuery->fetch();
            if (!$reward || (int) $reward['stock'] < 1 || $balance < (int) $reward['points_cost']) {
                $pdo->rollBack();
                setFlash('error', 'This reward is unavailable or you do not have enough points.');
                redirect('dashboard');
            }

            $pdo->prepare('UPDATE users SET points_balance = points_balance - ? WHERE id = ?')
                ->execute([$reward['points_cost'], $account['id']]);
            $pdo->prepare('UPDATE rewards SET stock = stock - 1 WHERE id = ?')->execute([$rewardId]);
            $pdo->prepare(
                "INSERT INTO points_ledger (user_id, delta, reason) VALUES (?, ?, ?)"
            )->execute([$account['id'], -(int) $reward['points_cost'], 'Reward claimed: ' . $reward['name']]);
            $pdo->prepare(
                'INSERT INTO reward_redemptions (user_id, reward_id, points_spent) VALUES (?, ?, ?)'
            )->execute([$account['id'], $rewardId, $reward['points_cost']]);
            $pdo->commit();

            $_SESSION['user']['points_balance'] = $balance - (int) $reward['points_cost'];
            setFlash('success', 'Reward claimed. Contact the factory to arrange collection or delivery.');
        } catch (Throwable $exception) {
            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            }
            throw $exception;
        }
        redirect('dashboard');
    }

    if ($action === 'create_product') {
        requireAdmin();
        $name = postString('name');
        $sku = strtoupper(postString('sku'));
        if ($name === '' || $sku === '' || strlen($name) > 150 || strlen($sku) > 80) {
            setFlash('error', 'Enter a product name and SKU (maximum 150 and 80 characters).');
        } else {
            try {
                $pdo->prepare('INSERT INTO products (name, sku) VALUES (?, ?)')->execute([$name, $sku]);
                setFlash('success', 'Product added.');
            } catch (PDOException $exception) {
                if ($exception->getCode() === '23000') {
                    setFlash('error', 'That SKU is already in use.');
                    redirect('admin');
                }
                throw $exception;
            }
        }
        redirect('admin');
    }

    if ($action === 'generate_codes') {
        requireAdmin();
        $productId = filter_var($_POST['product_id'] ?? null, FILTER_VALIDATE_INT);
        $points = filter_var($_POST['points'] ?? null, FILTER_VALIDATE_INT);
        $quantity = filter_var($_POST['quantity'] ?? null, FILTER_VALIDATE_INT);
        $productQuery = $pdo->prepare('SELECT id FROM products WHERE id = ? AND active = 1');
        $productQuery->execute([$productId]);
        if (!$productQuery->fetch() || !$points || $points > 10000 || !$quantity || $quantity > 100) {
            setFlash('error', 'Choose a product, points (1-10000), and quantity (1-100).');
            redirect('admin');
        }
        $insert = $pdo->prepare('INSERT INTO reward_codes (code_hash, product_id, points) VALUES (?, ?, ?)');
        $newCodes = [];
        $pdo->beginTransaction();
        try {
            for ($i = 0; $i < $quantity; $i++) {
                $code = 'CL-' . strtoupper(bin2hex(random_bytes(8)));
                $insert->execute([hash('sha256', $code), $productId, $points]);
                $newCodes[] = $code;
            }
            $pdo->commit();
        } catch (Throwable $exception) {
            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            }
            throw $exception;
        }
        $_SESSION['new_codes'] = $newCodes;
        setFlash('success', 'Codes generated. Copy or print them now; they are shown only once.');
        redirect('admin');
    }

    if ($action === 'create_reward') {
        requireAdmin();
        $name = postString('name');
        $description = postString('description');
        $cost = filter_var($_POST['points_cost'] ?? null, FILTER_VALIDATE_INT);
        $stock = filter_var($_POST['stock'] ?? null, FILTER_VALIDATE_INT);
        if ($name === '' || strlen($name) > 150 || strlen($description) > 500 || !$cost || $cost > 1000000 || $stock === false || $stock < 0 || $stock > 1000000) {
            setFlash('error', 'Enter a reward name, a positive points cost, and stock from 0 to 1,000,000.');
        } else {
            $pdo->prepare('INSERT INTO rewards (name, description, points_cost, stock) VALUES (?, ?, ?, ?)')
                ->execute([$name, $description, $cost, $stock]);
            setFlash('success', 'Reward added.');
        }
        redirect('admin');
    }

    setFlash('error', 'Unknown form action.');
    redirect();
}

$flash = $_SESSION['flash'] ?? null;
unset($_SESSION['flash']);
$newCodes = $_SESSION['new_codes'] ?? [];
unset($_SESSION['new_codes']);

function formToken(): string
{
    return '<input type="hidden" name="csrf_token" value="' . e(csrfToken()) . '">';
}
?>
<!doctype html>
<html lang="en">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>BoxPoints | Customer Loyalty</title>
    <link rel="stylesheet" href="assets/style.css">
</head>
<body>
<header class="topbar">
    <a class="brand" href="index.php">BoxPoints</a>
    <nav>
        <?php if ($user): ?>
            <a href="index.php?page=dashboard">My account</a>
            <?php if ($user['role'] === 'admin'): ?><a href="index.php?page=admin">Owner dashboard</a><?php endif; ?>
            <form method="post" class="inline-form">
                <?= formToken() ?><input type="hidden" name="action" value="logout">
                <button class="nav-button" type="submit">Sign out</button>
            </form>
        <?php else: ?>
            <a href="index.php?page=login">Sign in</a>
            <a href="index.php?page=register">Create account</a>
        <?php endif; ?>
    </nav>
</header>
<main class="container">
    <?php if ($flash): ?>
        <div class="notice <?= e($flash['type']) ?>" role="status"><?= e($flash['message']) ?></div>
    <?php endif; ?>

    <?php if ($page === 'setup'): ?>
        <?php $admins = (int) $pdo->query("SELECT COUNT(*) FROM users WHERE role = 'admin'")->fetchColumn(); ?>
        <section class="panel narrow">
            <h1>Set up the owner account</h1>
            <?php if ($admins === 0): ?>
                <p>This one-time form is available only until the first administrator is created.</p>
                <form method="post" class="stack">
                    <?= formToken() ?><input type="hidden" name="action" value="setup_admin">
                    <label>Name <input name="name" maxlength="100" required></label>
                    <label>Email <input type="email" name="email" maxlength="190" required></label>
                    <label>Password (at least 12 characters) <input type="password" name="password" minlength="12" required></label>
                    <button type="submit">Create owner account</button>
                </form>
            <?php else: ?>
                <p>The owner account is already set up. <a href="index.php?page=login">Sign in</a>.</p>
            <?php endif; ?>
        </section>
    <?php elseif ($page === 'login'): ?>
        <section class="panel narrow">
            <h1>Sign in</h1>
            <form method="post" class="stack">
                <?= formToken() ?><input type="hidden" name="action" value="login">
                <label>Email <input type="email" name="email" required autocomplete="email"></label>
                <label>Password <input type="password" name="password" required autocomplete="current-password"></label>
                <button type="submit">Sign in</button>
            </form>
            <p>New customer? <a href="index.php?page=register">Create an account</a>.</p>
        </section>
    <?php elseif ($page === 'register'): ?>
        <section class="panel narrow">
            <h1>Create a customer account</h1>
            <form method="post" class="stack">
                <?= formToken() ?><input type="hidden" name="action" value="register">
                <label>Name <input name="name" maxlength="100" required autocomplete="name"></label>
                <label>Email <input type="email" name="email" maxlength="190" required autocomplete="email"></label>
                <label>Password (at least 10 characters) <input type="password" name="password" minlength="10" required autocomplete="new-password"></label>
                <button type="submit">Create account</button>
            </form>
        </section>
    <?php elseif ($page === 'admin'): ?>
        <?php
        $owner = requireAdmin();
        $products = $pdo->query('SELECT id, name, sku FROM products WHERE active = 1 ORDER BY name')->fetchAll();
        $rewards = $pdo->query('SELECT id, name, points_cost, stock, active FROM rewards ORDER BY id DESC')->fetchAll();
        $members = $pdo->query("SELECT id, name, email, points_balance, created_at FROM users WHERE role = 'customer' ORDER BY created_at DESC LIMIT 50")->fetchAll();
        $redemptions = $pdo->query(
            'SELECT u.name AS customer, r.name AS reward, rr.points_spent, rr.created_at
             FROM reward_redemptions rr JOIN users u ON u.id = rr.user_id
             JOIN rewards r ON r.id = rr.reward_id ORDER BY rr.created_at DESC LIMIT 50'
        )->fetchAll();
        $codeClaims = $pdo->query(
            'SELECT u.name AS customer, p.name AS product, rc.points, rc.redeemed_at
             FROM reward_codes rc JOIN users u ON u.id = rc.redeemed_by
             JOIN products p ON p.id = rc.product_id ORDER BY rc.redeemed_at DESC LIMIT 50'
        )->fetchAll();
        $stats = $pdo->query(
            "SELECT (SELECT COUNT(*) FROM users WHERE role = 'customer') AS customers,
                    (SELECT COUNT(*) FROM reward_codes WHERE redeemed_by IS NOT NULL) AS codes_redeemed,
                    (SELECT COALESCE(SUM(points_spent), 0) FROM reward_redemptions) AS points_spent"
        )->fetch();
        ?>
        <h1>Owner dashboard</h1>
        <div class="stats">
            <div class="stat"><strong><?= e($stats['customers']) ?></strong><span>Customers</span></div>
            <div class="stat"><strong><?= e($stats['codes_redeemed']) ?></strong><span>Codes redeemed</span></div>
            <div class="stat"><strong><?= e($stats['points_spent']) ?></strong><span>Points spent</span></div>
        </div>
        <?php if ($newCodes): ?>
            <section class="panel">
                <h2>New product codes — copy or print now</h2>
                <p>These codes are not stored in readable form and will not be shown again.</p>
                <pre class="code-list"><?= e(implode(PHP_EOL, $newCodes)) ?></pre>
            </section>
        <?php endif; ?>
        <div class="grid">
            <section class="panel">
                <h2>Add product</h2>
                <form method="post" class="stack">
                    <?= formToken() ?><input type="hidden" name="action" value="create_product">
                    <label>Product name <input name="name" maxlength="150" required></label>
                    <label>SKU <input name="sku" maxlength="80" required></label>
                    <button type="submit">Add product</button>
                </form>
            </section>
            <section class="panel">
                <h2>Generate box codes</h2>
                <?php if (!$products): ?><p>Add a product first.</p><?php else: ?>
                    <form method="post" class="stack">
                        <?= formToken() ?><input type="hidden" name="action" value="generate_codes">
                        <label>Product <select name="product_id" required>
                            <?php foreach ($products as $product): ?>
                                <option value="<?= e($product['id']) ?>"><?= e($product['name']) ?> (<?= e($product['sku']) ?>)</option>
                            <?php endforeach; ?>
                        </select></label>
                        <label>Points per box <input type="number" name="points" min="1" max="10000" value="10" required></label>
                        <label>Number of codes (max 100) <input type="number" name="quantity" min="1" max="100" value="10" required></label>
                        <button type="submit">Generate codes</button>
                    </form>
                <?php endif; ?>
            </section>
            <section class="panel">
                <h2>Add reward</h2>
                <form method="post" class="stack">
                    <?= formToken() ?><input type="hidden" name="action" value="create_reward">
                    <label>Reward name <input name="name" maxlength="150" required></label>
                    <label>Description <textarea name="description" maxlength="500" rows="2"></textarea></label>
                    <label>Points cost <input type="number" name="points_cost" min="1" required></label>
                    <label>Stock <input type="number" name="stock" min="0" value="1" required></label>
                    <button type="submit">Add reward</button>
                </form>
            </section>
        </div>
        <section class="panel">
            <h2>Rewards</h2>
            <div class="table-wrap"><table><thead><tr><th>Reward</th><th>Points</th><th>Stock</th></tr></thead><tbody>
                <?php foreach ($rewards as $reward): ?>
                    <tr><td><?= e($reward['name']) ?></td><td><?= e($reward['points_cost']) ?></td><td><?= e($reward['stock']) ?></td></tr>
                <?php endforeach; ?>
            </tbody></table></div>
        </section>
        <section class="panel">
            <h2>Recent customers (latest 50)</h2>
            <div class="table-wrap"><table><thead><tr><th>Name</th><th>Email</th><th>Points</th><th>Joined</th></tr></thead><tbody>
                <?php foreach ($members as $member): ?>
                    <tr><td><?= e($member['name']) ?></td><td><?= e($member['email']) ?></td><td><?= e($member['points_balance']) ?></td><td><?= e($member['created_at']) ?></td></tr>
                <?php endforeach; ?>
            </tbody></table></div>
        </section>
        <section class="panel">
            <h2>Recent code claims (latest 50)</h2>
            <div class="table-wrap"><table><thead><tr><th>Customer</th><th>Product</th><th>Points</th><th>Time</th></tr></thead><tbody>
                <?php foreach ($codeClaims as $claim): ?>
                    <tr><td><?= e($claim['customer']) ?></td><td><?= e($claim['product']) ?></td><td><?= e($claim['points']) ?></td><td><?= e($claim['redeemed_at']) ?></td></tr>
                <?php endforeach; ?>
            </tbody></table></div>
        </section>
        <section class="panel">
            <h2>Recent reward claims (latest 50)</h2>
            <div class="table-wrap"><table><thead><tr><th>Customer</th><th>Reward</th><th>Points</th><th>Time</th></tr></thead><tbody>
                <?php foreach ($redemptions as $claim): ?>
                    <tr><td><?= e($claim['customer']) ?></td><td><?= e($claim['reward']) ?></td><td><?= e($claim['points_spent']) ?></td><td><?= e($claim['created_at']) ?></td></tr>
                <?php endforeach; ?>
            </tbody></table></div>
        </section>
    <?php elseif ($page === 'dashboard'): ?>
        <?php
        $account = requireLogin();
        $balanceQuery = $pdo->prepare('SELECT points_balance FROM users WHERE id = ?');
        $balanceQuery->execute([$account['id']]);
        $balance = (int) $balanceQuery->fetchColumn();
        $availableRewards = $pdo->query('SELECT id, name, description, points_cost, stock FROM rewards WHERE active = 1 AND stock > 0 ORDER BY points_cost')->fetchAll();
        $ledgerQuery = $pdo->prepare('SELECT delta, reason, created_at FROM points_ledger WHERE user_id = ? ORDER BY created_at DESC LIMIT 20');
        $ledgerQuery->execute([$account['id']]);
        $ledger = $ledgerQuery->fetchAll();
        $_SESSION['user']['points_balance'] = $balance;
        ?>
        <h1>Welcome, <?= e($account['name']) ?></h1>
        <section class="balance-card"><span>Your points balance</span><strong><?= e($balance) ?></strong></section>
        <div class="grid">
            <section class="panel">
                <h2>Enter a product code</h2>
                <p>Find the one-time code inside a box from the factory.</p>
                <form method="post" class="stack">
                    <?= formToken() ?><input type="hidden" name="action" value="redeem_code">
                    <label>Code <input name="code" placeholder="CL-0123456789ABCDEF" maxlength="19" required></label>
                    <button type="submit">Add points</button>
                </form>
            </section>
            <section class="panel">
                <h2>Available rewards</h2>
                <?php if (!$availableRewards): ?><p>No rewards are available right now.</p><?php endif; ?>
                <?php foreach ($availableRewards as $reward): ?>
                    <div class="reward-row">
                        <div><strong><?= e($reward['name']) ?></strong><p><?= e($reward['description']) ?></p><small><?= e($reward['points_cost']) ?> points · <?= e($reward['stock']) ?> left</small></div>
                        <form method="post">
                            <?= formToken() ?><input type="hidden" name="action" value="claim_reward">
                            <input type="hidden" name="reward_id" value="<?= e($reward['id']) ?>">
                            <button type="submit" <?= $balance < (int) $reward['points_cost'] ? 'disabled' : '' ?>>Claim</button>
                        </form>
                    </div>
                <?php endforeach; ?>
            </section>
        </div>
        <section class="panel">
            <h2>Points activity</h2>
            <?php if (!$ledger): ?><p>Your activity will appear here after you earn or use points.</p><?php else: ?>
                <div class="table-wrap"><table><thead><tr><th>Activity</th><th>Points</th><th>Date</th></tr></thead><tbody>
                    <?php foreach ($ledger as $entry): ?>
                        <tr><td><?= e($entry['reason']) ?></td><td><?= (int) $entry['delta'] > 0 ? '+' : '' ?><?= e($entry['delta']) ?></td><td><?= e($entry['created_at']) ?></td></tr>
                    <?php endforeach; ?>
                </tbody></table></div>
            <?php endif; ?>
        </section>
    <?php else: ?>
        <section class="hero">
            <p class="eyebrow">CUSTOMER LOYALTY REWARDS</p>
            <h1>Every box can bring you closer to a reward.</h1>
            <p>Create an account, enter the unique code inside your product box, and exchange earned points for available rewards.</p>
            <div class="actions"><a class="button" href="index.php?page=register">Join for free</a><a class="button secondary" href="index.php?page=login">Sign in</a></div>
        </section>
        <p class="setup-link"><a href="index.php?page=setup">First-time owner setup</a></p>
    <?php endif; ?>
</main>
<footer>BoxPoints · Customer Loyalty Rewards</footer>
</body>
</html>
