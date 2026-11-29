<?php
declare(strict_types=1);

ini_set('session.use_strict_mode', '1');
$isHttps = isset($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off';
session_set_cookie_params(['httponly' => true,'secure' => $isHttps,'samesite' => 'Lax','path' => '/']);
session_start();
require __DIR__ . DIRECTORY_SEPARATOR . 'config.php';
require __DIR__ . DIRECTORY_SEPARATOR . 'includes' . DIRECTORY_SEPARATOR . 'functions.php';

header('X-Content-Type-Options: nosniff');
header('X-Frame-Options: DENY');
header('Referrer-Policy: same-origin');

$page = is_string($_GET['page'] ?? null) ? $_GET['page'] : 'home';
$user = currentUser();

/* ══════════════════════════════════════════════
   HELPER FUNCTIONS
══════════════════════════════════════════════ */
function getTier(int $pts): array {
    if ($pts >= 5000) return ['name'=>'Diamond','class'=>'tier-diamond','icon'=>'💎','next'=>null,'next_at'=>null,'min'=>5000,'color'=>'#8EB4D4'];
    if ($pts >= 2000) return ['name'=>'Gold',   'class'=>'tier-gold',   'icon'=>'🥇','next'=>'Diamond','next_at'=>5000,'min'=>2000,'color'=>'#C8A93A'];
    if ($pts >= 500)  return ['name'=>'Silver', 'class'=>'tier-silver', 'icon'=>'🥈','next'=>'Gold',   'next_at'=>2000,'min'=>500, 'color'=>'#9AAABB'];
    return                   ['name'=>'Bronze', 'class'=>'tier-bronze', 'icon'=>'🥉','next'=>'Silver', 'next_at'=>500, 'min'=>0,   'color'=>'#A67B52'];
}
function tierPct(int $pts, array $t): int {
    if ($t['next_at'] === null) return 100;
    return (int) min(100, max(0, round(($pts - $t['min']) / ($t['next_at'] - $t['min']) * 100)));
}
function rewardEmoji(string $n): string {
    $n = strtolower($n);
    if (str_contains($n,'voucher')||str_contains($n,'discount')) return '🎟️';
    if (str_contains($n,'shirt')||str_contains($n,'tshirt'))     return '👕';
    if (str_contains($n,'mug')||str_contains($n,'cup'))          return '☕';
    if (str_contains($n,'bag')||str_contains($n,'backpack'))     return '🎒';
    if (str_contains($n,'cash')||str_contains($n,'money'))       return '💵';
    if (str_contains($n,'phone')||str_contains($n,'mobile'))     return '📱';
    if (str_contains($n,'trip')||str_contains($n,'travel'))      return '✈️';
    if (str_contains($n,'gift'))                                 return '🎁';
    if (str_contains($n,'watch'))                                return '⌚';
    if (str_contains($n,'book'))                                 return '📚';
    if (str_contains($n,'food')||str_contains($n,'meal'))        return '🍽️';
    return '🏆';
}
function avatarClass(string $name): string {
    $l = strtolower($name[0] ?? 'a');
    return 'av-'.(ctype_alpha($l)?$l:'a');
}
function avatarInitials(string $name): string {
    $p = explode(' ', trim($name));
    $i = strtoupper($p[0][0] ?? '?');
    if (isset($p[1][0])) $i .= strtoupper($p[1][0]);
    return $i;
}
function formToken(): string {
    return '<input type="hidden" name="csrf_token" value="'.e(csrfToken()).'">';
}

/* ══════════════════════════════════════════════
   POST HANDLERS
══════════════════════════════════════════════ */
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    verifyCsrf();
    $action = postString('action');

    // ── Setup admin ──────────────────────────
    if ($action === 'setup_admin') {
        $name=$name=postString('name'); $email=strtolower(postString('email')); $password=postRawString('password');
        $cnt=(int)$pdo->query("SELECT COUNT(*) FROM users WHERE role='admin'")->fetchColumn();
        if ($cnt>0){setFlash('error','Admin already exists.');redirect('login');}
        if ($name===''||!filter_var($email,FILTER_VALIDATE_EMAIL)||strlen($password)<12){setFlash('error','Name, valid email, and 12-char password required.');redirect('setup');}
        try{$pdo->prepare("INSERT INTO users(name,email,password_hash,role)VALUES(?,?,?,'admin')")->execute([$name,$email,password_hash($password,PASSWORD_DEFAULT)]);}
        catch(PDOException $ex){if($ex->getCode()==='23000'){setFlash('error','Email already in use.');redirect('setup');}throw $ex;}
        setFlash('success','Admin account created. Sign in now.');redirect('login');
    }

    // ── Register ─────────────────────────────
    if ($action === 'register') {
        $name=postString('name'); $email=strtolower(postString('email')); $password=postRawString('password');
        if ($name===''||!filter_var($email,FILTER_VALIDATE_EMAIL)||strlen($password)<10){setFlash('error','Name, valid email, and 10-char password required.');redirect('register');}
        try{$pdo->prepare("INSERT INTO users(name,email,password_hash)VALUES(?,?,?)")->execute([$name,$email,password_hash($password,PASSWORD_DEFAULT)]);}
        catch(PDOException $ex){if($ex->getCode()==='23000'){setFlash('error','Email already registered.');redirect('register');}throw $ex;}
        setFlash('success','🎉 Account created! Sign in to start earning points.');redirect('login');
    }

    // ── Login ─────────────────────────────────
    if ($action === 'login') {
        $email=strtolower(postString('email'));
        $st=$pdo->prepare('SELECT id,name,email,password_hash,role,points_balance FROM users WHERE email=?');
        $st->execute([$email]); $acc=$st->fetch();
        if ($acc&&password_verify(postRawString('password'),$acc['password_hash'])){
            session_regenerate_id(true); unset($acc['password_hash']); $_SESSION['user']=$acc;
            redirect($acc['role']==='admin'?'admin':'dashboard');
        }
        setFlash('error','Incorrect email or password.'); redirect('login');
    }

    // ── Logout ────────────────────────────────
    if ($action === 'logout') {
        $_SESSION=[]; session_regenerate_id(true);
        setFlash('success','Signed out. See you soon!'); redirect('home');
    }

    // ── Redeem Code ───────────────────────────
    if ($action === 'redeem_code') {
        $account=requireLogin();
        $code=strtoupper(preg_replace('/\s+/','',(string)postString('code')));
        if (!preg_match('/^CL-[A-F0-9]{16}$/',$code)){setFlash('error','Invalid code format. Use CL-XXXXXXXXXXXXXXXX.');redirect('dashboard');}
        $pdo->beginTransaction();
        try {
            $pdo->prepare('DELETE FROM code_attempts WHERE user_id=? AND created_at < NOW()-INTERVAL 1 HOUR')->execute([$account['id']]);
            $att=$pdo->prepare('SELECT COUNT(*) FROM code_attempts WHERE user_id=? AND created_at>=NOW()-INTERVAL 1 HOUR');
            $att->execute([$account['id']]);
            if ((int)$att->fetchColumn()>=10){$pdo->rollBack();setFlash('error','Too many attempts. Try again in an hour.');redirect('dashboard');}
            $pdo->prepare('INSERT INTO code_attempts(user_id)VALUES(?)')->execute([$account['id']]);
            $lk=$pdo->prepare('SELECT id,points,redeemed_by FROM reward_codes WHERE code_hash=? FOR UPDATE');
            $lk->execute([hash('sha256',$code)]); $rc=$lk->fetch();
            if (!$rc||$rc['redeemed_by']!==null){$pdo->commit();setFlash('error','Code is invalid or already used.');redirect('dashboard');}
            $pdo->prepare('UPDATE reward_codes SET redeemed_by=?,redeemed_at=NOW() WHERE id=?')->execute([$account['id'],$rc['id']]);
            $pdo->prepare('UPDATE users SET points_balance=points_balance+? WHERE id=?')->execute([$rc['points'],$account['id']]);
            $pdo->prepare('INSERT INTO points_ledger(user_id,delta,reason,reward_code_id)VALUES(?,?,?,?)')->execute([$account['id'],$rc['points'],'Product purchase code',$rc['id']]);
            $pdo->commit();
            $_SESSION['user']['points_balance']=(int)$account['points_balance']+(int)$rc['points'];
            setFlash('success','✅ Code accepted! +'.(int)$rc['points'].' points added to your balance.');
        } catch (Throwable $ex){if($pdo->inTransaction())$pdo->rollBack();throw $ex;}
        redirect('dashboard');
    }

    // ── Claim Reward ──────────────────────────
    if ($action === 'claim_reward') {
        $account=requireLogin();
        $rid=filter_var($_POST['reward_id']??null,FILTER_VALIDATE_INT);
        if (!$rid||$rid<1){setFlash('error','Invalid reward.');redirect('dashboard');}
        $pdo->beginTransaction();
        try {
            $bq=$pdo->prepare('SELECT points_balance FROM users WHERE id=? FOR UPDATE'); $bq->execute([$account['id']]); $bal=(int)$bq->fetchColumn();
            $rq=$pdo->prepare('SELECT id,name,points_cost,stock FROM rewards WHERE id=? AND active=1 FOR UPDATE'); $rq->execute([$rid]); $rw=$rq->fetch();
            if (!$rw||(int)$rw['stock']<1||$bal<(int)$rw['points_cost']){$pdo->rollBack();setFlash('error','Reward unavailable or insufficient points.');redirect('dashboard');}
            $pdo->prepare('UPDATE users SET points_balance=points_balance-? WHERE id=?')->execute([$rw['points_cost'],$account['id']]);
            $pdo->prepare('UPDATE rewards SET stock=stock-1 WHERE id=?')->execute([$rid]);
            $pdo->prepare("INSERT INTO points_ledger(user_id,delta,reason)VALUES(?,?,?)")->execute([$account['id'],-(int)$rw['points_cost'],'Reward: '.$rw['name']]);
            $pdo->prepare('INSERT INTO reward_redemptions(user_id,reward_id,points_spent)VALUES(?,?,?)')->execute([$account['id'],$rid,$rw['points_cost']]);
            $pdo->commit();
            $_SESSION['user']['points_balance']=$bal-(int)$rw['points_cost'];
            setFlash('success','🏆 Reward claimed: '.$rw['name'].'. Contact us to arrange delivery.');
        } catch (Throwable $ex){if($pdo->inTransaction())$pdo->rollBack();throw $ex;}
        redirect('dashboard');
    }

    // ── Create Product ────────────────────────
    if ($action === 'create_product') {
        requireAdmin(); $name=postString('name'); $sku=strtoupper(postString('sku'));
        if ($name===''||$sku===''||strlen($name)>150||strlen($sku)>80){setFlash('error','Name and SKU required (max 150 / 80 chars).');}
        else{try{$pdo->prepare('INSERT INTO products(name,sku)VALUES(?,?)')->execute([$name,$sku]);setFlash('success','Product "'.$name.'" added.');}
        catch(PDOException $ex){if($ex->getCode()==='23000'){setFlash('error','SKU already in use.');redirect('admin');}throw $ex;}}
        redirect('admin');
    }

    // ── Generate Codes ────────────────────────
    if ($action === 'generate_codes') {
        requireAdmin();
        $pid=filter_var($_POST['product_id']??null,FILTER_VALIDATE_INT);
        $pts=filter_var($_POST['points']??null,FILTER_VALIDATE_INT);
        $qty=filter_var($_POST['quantity']??null,FILTER_VALIDATE_INT);
        $pq=$pdo->prepare('SELECT id FROM products WHERE id=? AND active=1'); $pq->execute([$pid]);
        if (!$pq->fetch()||!$pts||$pts>10000||!$qty||$qty>100){setFlash('error','Invalid inputs. Points 1-10,000 · Quantity 1-100.');redirect('admin');}
        $ins=$pdo->prepare('INSERT INTO reward_codes(code_hash,product_id,points)VALUES(?,?,?)');
        $newCodes=[]; $pdo->beginTransaction();
        try{for($i=0;$i<$qty;$i++){$c='CL-'.strtoupper(bin2hex(random_bytes(8)));$ins->execute([hash('sha256',$c),$pid,$pts]);$newCodes[]=$c;}$pdo->commit();}
        catch(Throwable $ex){if($pdo->inTransaction())$pdo->rollBack();throw $ex;}
        $_SESSION['new_codes']=$newCodes;
        setFlash('success',count($newCodes).' codes generated. Copy/print now — shown only once.');redirect('admin');
    }

    // ── Create Reward ─────────────────────────
    if ($action === 'create_reward') {
        requireAdmin(); $name=postString('name'); $desc=postString('description');
        $cost=filter_var($_POST['points_cost']??null,FILTER_VALIDATE_INT);
        $stock=filter_var($_POST['stock']??null,FILTER_VALIDATE_INT);
        if ($name===''||strlen($name)>150||strlen($desc)>500||!$cost||$cost>1000000||$stock===false||$stock<0||$stock>1000000)
            {setFlash('error','Enter name, positive cost, and stock 0–1,000,000.');}
        else{$pdo->prepare('INSERT INTO rewards(name,description,points_cost,stock)VALUES(?,?,?,?)')->execute([$name,$desc,$cost,$stock]);setFlash('success','Reward "'.$name.'" added.');}
        redirect('admin');
    }

    // ── Toggle Reward ─────────────────────────
    if ($action === 'toggle_reward') {
        requireAdmin();
        $rid=filter_var($_POST['reward_id']??null,FILTER_VALIDATE_INT);
        if ($rid) $pdo->prepare('UPDATE rewards SET active=1-active WHERE id=?')->execute([$rid]);
        setFlash('success','Reward status updated.');redirect('admin');
    }

    setFlash('error','Unknown action.'); redirect();
}

$flash    = $_SESSION['flash'] ?? null; unset($_SESSION['flash']);
$newCodes = $_SESSION['new_codes'] ?? []; unset($_SESSION['new_codes']);
?>
<!doctype html>
<html lang="en">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<meta name="description" content="BoxPoints — Earn loyalty points with every product purchase and redeem them for amazing rewards.">
<meta name="theme-color" content="#1C1A16">
<title>BoxPoints <?= $page !== 'home' ? '— '.ucfirst($page) : '| Customer Loyalty' ?></title>
<link rel="preconnect" href="https://fonts.googleapis.com">
<link rel="preconnect" href="https://fonts.gstatic.com" crossorigin>
<link rel="stylesheet" href="https://fonts.googleapis.com/css2?family=Inter:wght@300;400;500;600;700;800&family=Space+Grotesk:wght@500;600;700&display=swap">
<link rel="stylesheet" href="assets/style.css">
</head>
<body>

<!-- ══ TOPBAR ══════════════════════════════════════════════ -->
<header class="topbar">
  <a class="brand" href="index.php"><span class="brand-dot"></span>BoxPoints</a>
  <nav>
    <?php if ($user): ?>
      <div class="nav-pill">
        <span class="nav-avatar"><?= e(avatarInitials($user['name'])) ?></span>
        <span><?= e(explode(' ',$user['name'])[0]) ?></span>
      </div>
      <a href="index.php?page=dashboard" <?= $page==='dashboard'?'class="nav-active"':'' ?>>Dashboard</a>
      <a href="index.php?page=profile"   <?= $page==='profile'  ?'class="nav-active"':'' ?>>Profile</a>
      <a href="index.php?page=leaderboard" <?= $page==='leaderboard'?'class="nav-active"':'' ?>>Leaderboard</a>
      <?php if ($user['role']==='admin'): ?>
        <a href="index.php?page=admin" <?= $page==='admin'?'class="nav-active"':'' ?>>Admin</a>
      <?php endif; ?>
      <form method="post" class="inline-form">
        <?= formToken() ?><input type="hidden" name="action" value="logout">
        <button class="nav-btn" type="submit">Sign out</button>
      </form>
    <?php else: ?>
      <a href="index.php">Home</a>
      <a href="index.php?page=leaderboard">Leaderboard</a>
      <a href="index.php?page=login">Sign in</a>
      <a href="index.php?page=register" style="background:var(--amber);color:#1A1814;padding:6px 16px;border-radius:100px;font-weight:700;font-size:.84rem;">Join free</a>
    <?php endif; ?>
  </nav>
</header>

<main class="container">

<?php if ($flash): ?>
  <div class="notice <?= e($flash['type']) ?>" id="flash-msg" role="alert">
    <?= e($flash['message']) ?>
    <button class="notice-close" onclick="this.parentElement.remove()" aria-label="Close">✕</button>
  </div>
<?php endif; ?>

<?php
/* ═══════════════════════════════════════════════════════════
   SETUP
═══════════════════════════════════════════════════════════ */
if ($page === 'setup'):
  $admins=(int)$pdo->query("SELECT COUNT(*) FROM users WHERE role='admin'")->fetchColumn();
?>
<section class="panel narrow mt-32">
  <div style="text-align:center;margin-bottom:26px">
    <div style="font-size:2.2rem;margin-bottom:10px">⚙️</div>
    <h1 style="font-size:1.7rem">First-time Setup</h1>
    <p style="margin-top:4px">Create your owner account to get started.</p>
  </div>
  <?php if ($admins === 0): ?>
  <form method="post" class="stack">
    <?= formToken() ?><input type="hidden" name="action" value="setup_admin">
    <label>Your Name <input name="name" maxlength="100" required placeholder="Jane Smith"></label>
    <label>Email <input type="email" name="email" maxlength="190" required placeholder="you@company.com"></label>
    <label>Password <span style="font-weight:400;text-transform:none;letter-spacing:0;color:var(--text-muted)">(min 12 chars)</span>
      <input type="password" name="password" minlength="12" required>
    </label>
    <button type="submit" class="btn-full">Create Owner Account →</button>
  </form>
  <?php else: ?>
  <div class="empty"><div class="empty-icon">✅</div><p>Owner account exists.</p>
    <a href="index.php?page=login" class="button mt-16" style="display:inline-flex">Sign in →</a></div>
  <?php endif; ?>
</section>

<?php
/* ═══════════════════════════════════════════════════════════
   LOGIN
═══════════════════════════════════════════════════════════ */
elseif ($page === 'login'):
?>
<section class="panel narrow mt-32">
  <div style="text-align:center;margin-bottom:26px">
    <div style="font-size:2.2rem;margin-bottom:10px">👋</div>
    <h1 style="font-size:1.7rem">Welcome back</h1>
    <p style="margin-top:4px">Sign in to your BoxPoints account.</p>
  </div>
  <form method="post" class="stack" id="login-form">
    <?= formToken() ?><input type="hidden" name="action" value="login">
    <label>Email <input type="email" name="email" required autocomplete="email" placeholder="you@example.com"></label>
    <label>Password <input type="password" name="password" required autocomplete="current-password" placeholder="••••••••••"></label>
    <button type="submit" class="btn-full" id="login-btn">Sign in →</button>
  </form>
  <p style="text-align:center;margin-top:18px;font-size:.86rem">New here? <a href="index.php?page=register">Create a free account</a></p>
</section>

<?php
/* ═══════════════════════════════════════════════════════════
   REGISTER
═══════════════════════════════════════════════════════════ */
elseif ($page === 'register'):
?>
<section class="panel narrow mt-32">
  <div style="text-align:center;margin-bottom:26px">
    <div style="font-size:2.2rem;margin-bottom:10px">🎉</div>
    <h1 style="font-size:1.7rem">Join BoxPoints</h1>
    <p style="margin-top:4px">Start earning rewards with every purchase.</p>
  </div>
  <form method="post" class="stack" id="register-form">
    <?= formToken() ?><input type="hidden" name="action" value="register">
    <label>Full Name <input name="name" maxlength="100" required autocomplete="name" placeholder="Jane Smith"></label>
    <label>Email <input type="email" name="email" maxlength="190" required autocomplete="email" placeholder="you@example.com"></label>
    <label>Password <span style="font-weight:400;text-transform:none;letter-spacing:0;color:var(--text-muted)">(min 10 chars)</span>
      <input type="password" name="password" id="reg-pwd" minlength="10" required autocomplete="new-password" placeholder="Choose a strong password">
    </label>
    <div class="pwd-meter" id="pwd-meter" style="display:none">
      <div class="pwd-bar-bg"><div class="pwd-bar-fill" id="pwd-fill"></div></div>
      <span class="pwd-label text-muted" id="pwd-lbl"></span>
    </div>
    <button type="submit" class="btn-full">Create Account →</button>
  </form>
  <p style="text-align:center;margin-top:18px;font-size:.86rem">Already a member? <a href="index.php?page=login">Sign in</a></p>
</section>

<?php
/* ═══════════════════════════════════════════════════════════
   LEADERBOARD (public)
═══════════════════════════════════════════════════════════ */
elseif ($page === 'leaderboard'):
  $leaders=$pdo->query("SELECT name,points_balance FROM users WHERE role='customer' ORDER BY points_balance DESC LIMIT 20")->fetchAll();
  $medals=['🥇','🥈','🥉'];
?>
<div class="page-hdr">
  <div><h1>🏆 Leaderboard</h1><p>Top BoxPoints members ranked by total points earned.</p></div>
</div>
<section class="panel">
  <?php if (!$leaders): ?>
    <div class="empty"><div class="empty-icon">🏆</div><p>No members yet. Be the first!</p></div>
  <?php else: ?>
  <div style="display:flex;flex-direction:column;gap:9px">
  <?php foreach ($leaders as $i => $m):
    $t=getTier((int)$m['points_balance']); $rank=$i+1;
  ?>
    <div class="top-row <?= $i===0?'rank-1':'' ?>">
      <span class="medal"><?= isset($medals[$i]) ? $medals[$i] : "<span style='font-size:.9rem;color:var(--text-muted);font-weight:700;width:28px;text-align:center;display:inline-block'>#$rank</span>" ?></span>
      <div class="avatar av-sm <?= avatarClass($m['name']) ?>"><?= avatarInitials($m['name']) ?></div>
      <span style="flex:1;font-weight:600;font-size:.9rem;color:var(--text)"><?= e($m['name']) ?></span>
      <span class="tier-badge <?= $t['class'] ?>"><?= $t['icon'] ?> <?= $t['name'] ?></span>
      <span class="points-pill"><?= number_format((int)$m['points_balance']) ?> pts</span>
    </div>
  <?php endforeach; ?>
  </div>
  <?php endif; ?>
</section>

<?php
/* ═══════════════════════════════════════════════════════════
   PROFILE
═══════════════════════════════════════════════════════════ */
elseif ($page === 'profile'):
  $account=requireLogin();
  $bq=$pdo->prepare('SELECT points_balance FROM users WHERE id=?'); $bq->execute([$account['id']]); $balance=(int)$bq->fetchColumn();
  $tier=getTier($balance); $pct=tierPct($balance,$tier);
  $earnQ=$pdo->prepare('SELECT COALESCE(SUM(delta),0) FROM points_ledger WHERE user_id=? AND delta>0'); $earnQ->execute([$account['id']]); $earned=(int)$earnQ->fetchColumn();
  $spentQ=$pdo->prepare('SELECT COALESCE(ABS(SUM(delta)),0) FROM points_ledger WHERE user_id=? AND delta<0'); $spentQ->execute([$account['id']]); $spent=(int)$spentQ->fetchColumn();
  $codesCnt=$pdo->prepare('SELECT COUNT(*) FROM reward_codes WHERE redeemed_by=?'); $codesCnt->execute([$account['id']]); $codes=(int)$codesCnt->fetchColumn();
  $rwCnt=$pdo->prepare('SELECT COUNT(*) FROM reward_redemptions WHERE user_id=?'); $rwCnt->execute([$account['id']]); $rwCount=(int)$rwCnt->fetchColumn();
  $joinQ=$pdo->prepare('SELECT created_at FROM users WHERE id=?'); $joinQ->execute([$account['id']]); $joined=$joinQ->fetchColumn();
?>
<div class="page-hdr">
  <div><h1>My Profile</h1><p>Your account overview and stats.</p></div>
  <div class="page-hdr-actions">
    <a href="index.php?page=dashboard" class="button btn-ghost btn-sm">← Dashboard</a>
  </div>
</div>

<div class="grid">
  <!-- Profile info card -->
  <section class="panel panel-amber">
    <div class="profile-header">
      <div class="avatar av-lg <?= avatarClass($account['name']) ?>"><?= avatarInitials($account['name']) ?></div>
      <div class="profile-info">
        <h2><?= e($account['name']) ?></h2>
        <p><?= e($account['email']) ?></p>
        <span class="tier-badge <?= $tier['class'] ?>" style="margin-top:8px"><?= $tier['icon'] ?> <?= $tier['name'] ?> Member</span>
      </div>
    </div>
    <div style="margin-top:16px;padding-top:16px;border-top:1px solid var(--border)">
      <div class="tier-progress-labels">
        <span>Progress to <?= $tier['next'] ?? 'Max Tier' ?></span>
        <span><?= $pct ?>%</span>
      </div>
      <div class="tier-bar-bg"><div class="tier-bar-fill" style="width:<?= $pct ?>%"></div></div>
      <?php if ($tier['next']): ?>
        <div class="tier-next-hint mt-4"><?= number_format($tier['next_at']-$balance) ?> more points to <?= $tier['next'] ?></div>
      <?php else: ?>
        <div class="tier-next-hint mt-4">🎉 You've reached the highest tier!</div>
      <?php endif; ?>
    </div>
    <div style="margin-top:16px;padding-top:16px;border-top:1px solid var(--border);font-size:.8rem;color:var(--text-muted)">
      Member since <?= date('d M Y', strtotime($joined)) ?>
    </div>
  </section>

  <!-- Stats -->
  <div>
    <div class="grid-4" style="margin-top:0;margin-bottom:16px">
      <div class="stat s-amber" style="animation-delay:.05s">
        <div class="stat-icon">◈</div>
        <strong><?= number_format($balance) ?></strong>
        <small>Current Balance</small>
      </div>
      <div class="stat s-sage" style="animation-delay:.1s">
        <div class="stat-icon">⬆️</div>
        <strong><?= number_format($earned) ?></strong>
        <small>Total Earned</small>
      </div>
      <div class="stat s-err" style="animation-delay:.15s">
        <div class="stat-icon">🏆</div>
        <strong><?= number_format($spent) ?></strong>
        <small>Points Spent</small>
      </div>
      <div class="stat s-slate" style="animation-delay:.2s">
        <div class="stat-icon">📦</div>
        <strong><?= $codes ?></strong>
        <small>Codes Used</small>
      </div>
    </div>
    <section class="panel" style="animation-delay:.1s">
      <h2>🎁 Rewards Claimed</h2>
      <?php
        $myRw=$pdo->prepare('SELECT r.name,rr.points_spent,rr.created_at FROM reward_redemptions rr JOIN rewards r ON r.id=rr.reward_id WHERE rr.user_id=? ORDER BY rr.created_at DESC LIMIT 5');
        $myRw->execute([$account['id']]); $myRewards=$myRw->fetchAll();
      ?>
      <?php if (!$myRewards): ?>
        <div class="empty" style="padding:24px"><div class="empty-icon">🏆</div><p>No rewards claimed yet.</p></div>
      <?php else: ?>
        <div style="display:flex;flex-direction:column;gap:4px">
        <?php foreach ($myRewards as $rw): ?>
          <div style="display:flex;align-items:center;justify-content:space-between;padding:9px 12px;border-radius:var(--r-sm);background:var(--bg-raised);gap:12px">
            <span style="font-size:.88rem;color:var(--text)"><?= rewardEmoji($rw['name']) ?> <?= e($rw['name']) ?></span>
            <span style="font-size:.78rem;color:var(--error);font-weight:700">-<?= number_format((int)$rw['points_spent']) ?> pts</span>
            <span style="font-size:.74rem;color:var(--text-muted)"><?= date('d M Y',strtotime($rw['created_at'])) ?></span>
          </div>
        <?php endforeach; ?>
        </div>
      <?php endif; ?>
    </section>
  </div>
</div>

<?php
/* ═══════════════════════════════════════════════════════════
   ADMIN DASHBOARD
═══════════════════════════════════════════════════════════ */
elseif ($page === 'admin'):
  $owner=requireAdmin();
  $products   =$pdo->query('SELECT id,name,sku FROM products WHERE active=1 ORDER BY name')->fetchAll();
  $allProducts=$pdo->query('SELECT id,name,sku,active FROM products ORDER BY name')->fetchAll();
  $rewards    =$pdo->query('SELECT id,name,points_cost,stock,active,description FROM rewards ORDER BY id DESC')->fetchAll();
  $members    =$pdo->query("SELECT id,name,email,points_balance,created_at FROM users WHERE role='customer' ORDER BY created_at DESC LIMIT 50")->fetchAll();
  $redemptions=$pdo->query('SELECT u.name AS customer,r.name AS reward,rr.points_spent,rr.created_at FROM reward_redemptions rr JOIN users u ON u.id=rr.user_id JOIN rewards r ON r.id=rr.reward_id ORDER BY rr.created_at DESC LIMIT 50')->fetchAll();
  $codeClaims =$pdo->query('SELECT u.name AS customer,p.name AS product,rc.points,rc.redeemed_at FROM reward_codes rc JOIN users u ON u.id=rc.redeemed_by JOIN products p ON p.id=rc.product_id ORDER BY rc.redeemed_at DESC LIMIT 50')->fetchAll();
  $topMembers =$pdo->query("SELECT name,email,points_balance FROM users WHERE role='customer' ORDER BY points_balance DESC LIMIT 5")->fetchAll();
  $stats=$pdo->query(
    "SELECT (SELECT COUNT(*) FROM users WHERE role='customer') AS customers,
            (SELECT COUNT(*) FROM reward_codes WHERE redeemed_by IS NOT NULL) AS codes_redeemed,
            (SELECT COUNT(*) FROM reward_codes) AS codes_total,
            (SELECT COALESCE(SUM(points_spent),0) FROM reward_redemptions) AS points_spent,
            (SELECT COALESCE(SUM(points_balance),0) FROM users WHERE role='customer') AS pts_outstanding,
            (SELECT COUNT(*) FROM rewards WHERE active=1 AND stock>0) AS active_rewards"
  )->fetch();
  // 7-day activity (points earned per day)
  $daily=$pdo->query(
    "SELECT DATE(created_at) AS day, COALESCE(SUM(delta),0) AS total
     FROM points_ledger WHERE delta>0 AND created_at>=NOW()-INTERVAL 7 DAY
     GROUP BY DATE(created_at) ORDER BY day ASC"
  )->fetchAll(PDO::FETCH_KEY_PAIR);
?>
<div class="page-hdr">
  <div>
    <h1>Owner Dashboard</h1>
    <p>Manage products, codes, rewards and monitor your programme.</p>
  </div>
  <div class="page-hdr-actions">
    <span style="font-size:.78rem;color:var(--text-muted);background:var(--bg-card);border:1px solid var(--border);padding:5px 12px;border-radius:100px">
      📅 <?= date('D d M Y') ?>
    </span>
  </div>
</div>

<!-- Stats -->
<div class="stats">
  <div class="stat s-amber"><div class="stat-icon">👥</div><strong data-count="<?= e($stats['customers']) ?>"><?= e($stats['customers']) ?></strong><small>Customers</small></div>
  <div class="stat s-sage" style="animation-delay:.05s"><div class="stat-icon">🎟️</div><strong data-count="<?= e($stats['codes_redeemed']) ?>"><?= e($stats['codes_redeemed']) ?></strong><small>Codes Redeemed</small></div>
  <div class="stat s-amber" style="animation-delay:.1s"><div class="stat-icon">◈</div><strong data-count="<?= e($stats['points_spent']) ?>"><?= number_format((int)$stats['points_spent']) ?></strong><small>Points Spent</small></div>
  <div class="stat s-slate" style="animation-delay:.15s"><div class="stat-icon">💎</div><strong data-count="<?= e($stats['pts_outstanding']) ?>"><?= number_format((int)$stats['pts_outstanding']) ?></strong><small>Pts Outstanding</small></div>
  <div class="stat s-sage" style="animation-delay:.2s"><div class="stat-icon">🏆</div><strong><?= e($stats['active_rewards']) ?></strong><small>Active Rewards</small></div>
  <div class="stat s-amber" style="animation-delay:.25s"><div class="stat-icon">📦</div><strong><?= count($products) ?></strong><small>Products</small></div>
</div>

<!-- 7-day activity chart -->
<section class="panel mb-20" style="animation-delay:.05s">
  <div class="sec-hdr"><h2>📈 Points Earned — Last 7 Days</h2></div>
  <div class="chart-wrap"><canvas id="admin-chart"></canvas></div>
  <script>
  (function(){
    var days=[],vals=[],now=new Date();
    var stored=<?php
      $out=[];
      for($d=6;$d>=0;$d--){
        $day=date('Y-m-d',strtotime("-$d days"));
        $out[]=intval($daily[$day]??0);
      }
      echo json_encode($out);
    ?>;
    var labels=<?php
      $lbls=[];
      for($d=6;$d>=0;$d--) $lbls[]=date('D d',strtotime("-$d days"));
      echo json_encode($lbls);
    ?>;
    var c=document.getElementById('admin-chart');
    if(!c)return;
    var ctx=c.getContext('2d');
    var w=c.parentElement.clientWidth,h=160;
    c.width=w*devicePixelRatio;c.height=h*devicePixelRatio;
    ctx.scale(devicePixelRatio,devicePixelRatio);
    c.style.width=w+'px';c.style.height=h+'px';
    var max=Math.max.apply(null,stored)||1;
    var pad={l:38,r:14,t:14,b:30};
    var gw=w-pad.l-pad.r,gh=h-pad.t-pad.b;
    var n=stored.length,bw=gw/n*0.55,gap=gw/n;
    // grid lines
    ctx.strokeStyle='rgba(220,195,140,0.07)';ctx.lineWidth=1;
    for(var row=0;row<=4;row++){
      var y=pad.t+gh-(gh/4*row);
      ctx.beginPath();ctx.moveTo(pad.l,y);ctx.lineTo(pad.l+gw,y);ctx.stroke();
      ctx.fillStyle='rgba(125,114,96,0.7)';ctx.font='10px Inter';ctx.textAlign='right';
      ctx.fillText(Math.round(max/4*row),pad.l-5,y+3.5);
    }
    // bars
    var grad=ctx.createLinearGradient(0,pad.t,0,pad.t+gh);
    grad.addColorStop(0,'rgba(200,144,58,0.85)');
    grad.addColorStop(1,'rgba(93,158,130,0.4)');
    stored.forEach(function(v,i){
      var x=pad.l+gap*i+(gap-bw)/2;
      var bh=gh*(v/max);
      var by=pad.t+gh-bh;
      ctx.fillStyle=grad;
      var r=4;
      ctx.beginPath();
      ctx.moveTo(x+r,by);ctx.lineTo(x+bw-r,by);
      ctx.quadraticCurveTo(x+bw,by,x+bw,by+r);
      ctx.lineTo(x+bw,by+bh);ctx.lineTo(x,by+bh);ctx.lineTo(x,by+r);
      ctx.quadraticCurveTo(x,by,x+r,by);
      ctx.closePath();ctx.fill();
      // labels
      ctx.fillStyle='rgba(125,114,96,0.8)';ctx.font='9px Inter';ctx.textAlign='center';
      ctx.fillText(labels[i],x+bw/2,pad.t+gh+18);
      if(v>0){ctx.fillStyle='rgba(220,195,140,0.7)';ctx.fillText(v,x+bw/2,by-4);}
    });
  })();
  </script>
</section>

<!-- New codes -->
<?php if ($newCodes): ?>
<section class="panel panel-sage mb-20 print-target">
  <div class="sec-hdr">
    <h2 style="color:var(--sage-light)">🔑 Generated Codes</h2>
    <div style="display:flex;gap:7px">
      <button class="btn-sage btn-sm" onclick="copyAllCodes()">📋 Copy All</button>
      <button class="btn-slate btn-sm" onclick="downloadCodes()">⬇ Download .txt</button>
      <button class="btn-ghost btn-sm" onclick="window.print()">🖨 Print</button>
    </div>
  </div>
  <p style="font-size:.84rem;margin-bottom:12px">These codes are stored only as hashes. <strong style="color:var(--error)">Not shown again.</strong> Save them now.</p>
  <div class="code-box">
    <div class="code-box-header">
      <span>✦ <?= count($newCodes) ?> codes · <?= date('d M Y H:i') ?></span>
      <button class="btn-sage btn-xs" onclick="copyAllCodes()">Copy</button>
    </div>
    <pre class="code-list" id="codes-out"><?= e(implode(PHP_EOL,$newCodes)) ?></pre>
  </div>
</section>
<?php endif; ?>

<!-- Tabs -->
<div class="tab-nav" role="tablist">
  <button class="tab-btn active" onclick="switchTab('manage',this)">⚙️ Manage</button>
  <button class="tab-btn" onclick="switchTab('customers',this)">👥 Customers</button>
  <button class="tab-btn" onclick="switchTab('code-claims',this)">🎟️ Code Claims</button>
  <button class="tab-btn" onclick="switchTab('reward-claims',this)">🏆 Rewards</button>
  <button class="tab-btn" onclick="switchTab('top-members',this)">⭐ Top Members</button>
</div>

<!-- ── MANAGE TAB ── -->
<div id="tab-manage" class="tab-panel active">
<div class="grid">
  <section class="panel">
    <h2>📦 Add Product</h2>
    <form method="post" class="stack">
      <?= formToken() ?><input type="hidden" name="action" value="create_product">
      <label>Product Name <input name="name" maxlength="150" required placeholder="e.g. Premium Coffee Blend"></label>
      <label>SKU <input name="sku" maxlength="80" required placeholder="e.g. COFFEE-001" style="text-transform:uppercase;font-family:'Space Grotesk',monospace"></label>
      <button type="submit">Add Product</button>
    </form>
    <?php if ($allProducts): ?>
    <div style="margin-top:18px;padding-top:16px;border-top:1px solid var(--border)">
      <h3 class="text-muted" style="font-size:.74rem;text-transform:uppercase;letter-spacing:.07em;margin-bottom:9px">All Products</h3>
      <div style="display:flex;flex-direction:column;gap:5px">
        <?php foreach ($allProducts as $p): ?>
        <div style="display:flex;align-items:center;justify-content:space-between;padding:7px 11px;background:var(--bg-raised);border-radius:7px;gap:10px">
          <span style="font-size:.85rem;color:var(--text);font-weight:600"><?= e($p['name']) ?></span>
          <span style="font-family:'Space Grotesk',monospace;font-size:.74rem;color:var(--amber-light);background:var(--amber-glow);padding:2px 8px;border-radius:5px"><?= e($p['sku']) ?></span>
          <span class="chip <?= $p['active']?'chip-sage':'chip-muted' ?>"><?= $p['active']?'Active':'Off' ?></span>
        </div>
        <?php endforeach; ?>
      </div>
    </div>
    <?php endif; ?>
  </section>

  <section class="panel panel-amber">
    <h2>🔑 Generate Box Codes</h2>
    <?php if (!$products): ?>
      <div class="empty" style="padding:24px"><div class="empty-icon">📦</div><p>Add a product first.</p></div>
    <?php else: ?>
    <form method="post" class="stack">
      <?= formToken() ?><input type="hidden" name="action" value="generate_codes">
      <label>Product
        <select name="product_id" required>
          <?php foreach ($products as $p): ?>
            <option value="<?= e($p['id']) ?>"><?= e($p['name']) ?> (<?= e($p['sku']) ?>)</option>
          <?php endforeach; ?>
        </select>
      </label>
      <label>Points per code <input type="number" name="points" min="1" max="10000" value="10" required></label>
      <label>Quantity <span style="font-weight:400;text-transform:none;letter-spacing:0;color:var(--text-muted)">(max 100)</span>
        <input type="number" name="quantity" min="1" max="100" value="10" required>
      </label>
      <button type="submit" class="btn-sage">⚡ Generate Codes</button>
    </form>
    <?php endif; ?>
  </section>

  <section class="panel panel-sage">
    <h2>🏆 Add Reward</h2>
    <form method="post" class="stack">
      <?= formToken() ?><input type="hidden" name="action" value="create_reward">
      <label>Reward Name <input name="name" maxlength="150" required placeholder="e.g. £10 Voucher"></label>
      <label>Description <textarea name="description" maxlength="500" rows="2" placeholder="Brief description…"></textarea></label>
      <label>Points Cost <input type="number" name="points_cost" min="1" required placeholder="e.g. 500"></label>
      <label>Stock <input type="number" name="stock" min="0" value="1" required></label>
      <button type="submit">Add Reward</button>
    </form>
  </section>

  <section class="panel">
    <h2>🎁 All Rewards</h2>
    <?php if (!$rewards): ?>
      <div class="empty" style="padding:24px"><div class="empty-icon">🏆</div><p>No rewards yet.</p></div>
    <?php else: ?>
    <div style="display:flex;flex-direction:column;gap:7px">
      <?php foreach ($rewards as $rw): ?>
      <div style="display:flex;align-items:center;gap:11px;padding:10px 13px;background:var(--bg-raised);border:1px solid var(--border);border-radius:var(--r-md);transition:border-color .2s"
           onmouseover="this.style.borderColor='var(--border-bright)'" onmouseout="this.style.borderColor='var(--border)'">
        <span style="font-size:1.2rem"><?= rewardEmoji($rw['name']) ?></span>
        <div style="flex:1;min-width:0">
          <div style="font-weight:600;font-size:.87rem;color:var(--text);overflow:hidden;text-overflow:ellipsis;white-space:nowrap"><?= e($rw['name']) ?></div>
          <div style="font-size:.74rem;color:var(--text-muted)"><?= number_format((int)$rw['points_cost']) ?> pts · <?= e($rw['stock']) ?> in stock</div>
        </div>
        <span class="chip <?= $rw['active']?'chip-sage':'chip-muted' ?>"><?= $rw['active']?'Active':'Off' ?></span>
        <form method="post" style="display:inline">
          <?= formToken() ?><input type="hidden" name="action" value="toggle_reward"><input type="hidden" name="reward_id" value="<?= e($rw['id']) ?>">
          <button type="submit" class="btn-ghost btn-xs" title="Toggle active"><?= $rw['active']?'Disable':'Enable' ?></button>
        </form>
      </div>
      <?php endforeach; ?>
    </div>
    <?php endif; ?>
  </section>
</div>
</div>

<!-- ── CUSTOMERS TAB ── -->
<div id="tab-customers" class="tab-panel">
<section class="panel">
  <div class="sec-hdr">
    <h2>👥 Customers <span style="font-weight:400;font-size:.8rem;color:var(--text-muted)">(latest 50)</span></h2>
  </div>
  <div class="search-box mb-12">
    <input type="text" placeholder="Search name or email…" oninput="filterTable('cust-tb',this.value,[0,1])">
  </div>
  <?php if (!$members): ?>
    <div class="empty"><div class="empty-icon">👥</div><p>No customers yet.</p></div>
  <?php else: ?>
  <div class="table-wrap"><table>
    <thead><tr><th>Customer</th><th>Email</th><th>Points</th><th>Tier</th><th>Joined</th></tr></thead>
    <tbody id="cust-tb">
    <?php foreach ($members as $m): $t=getTier((int)$m['points_balance']); ?>
      <tr>
        <td><div style="display:flex;align-items:center;gap:8px"><div class="avatar av-sm <?= avatarClass($m['name']) ?>"><?= avatarInitials($m['name']) ?></div><strong><?= e($m['name']) ?></strong></div></td>
        <td><?= e($m['email']) ?></td>
        <td><span class="points-pill"><?= number_format((int)$m['points_balance']) ?></span></td>
        <td><span class="tier-badge <?= $t['class'] ?>"><?= $t['icon'] ?> <?= $t['name'] ?></span></td>
        <td><?= date('d M Y',strtotime($m['created_at'])) ?></td>
      </tr>
    <?php endforeach; ?>
    </tbody>
  </table></div>
  <?php endif; ?>
</section>
</div>

<!-- ── CODE CLAIMS TAB ── -->
<div id="tab-code-claims" class="tab-panel">
<section class="panel">
  <div class="sec-hdr"><h2>🎟️ Code Claims <span style="font-weight:400;font-size:.8rem;color:var(--text-muted)">(latest 50)</span></h2></div>
  <div class="search-box mb-12">
    <input type="text" placeholder="Search customer or product…" oninput="filterTable('cc-tb',this.value,[0,1])">
  </div>
  <?php if (!$codeClaims): ?>
    <div class="empty"><div class="empty-icon">🎟️</div><p>No code claims yet.</p></div>
  <?php else: ?>
  <div class="table-wrap"><table>
    <thead><tr><th>Customer</th><th>Product</th><th>Points</th><th>Redeemed</th></tr></thead>
    <tbody id="cc-tb">
    <?php foreach ($codeClaims as $c): ?>
      <tr>
        <td><strong><?= e($c['customer']) ?></strong></td>
        <td><?= e($c['product']) ?></td>
        <td><span class="chip chip-sage">+<?= e($c['points']) ?></span></td>
        <td><?= date('d M Y H:i',strtotime($c['redeemed_at'])) ?></td>
      </tr>
    <?php endforeach; ?>
    </tbody>
  </table></div>
  <?php endif; ?>
</section>
</div>

<!-- ── REWARD CLAIMS TAB ── -->
<div id="tab-reward-claims" class="tab-panel">
<section class="panel">
  <div class="sec-hdr"><h2>🏆 Reward Claims <span style="font-weight:400;font-size:.8rem;color:var(--text-muted)">(latest 50)</span></h2></div>
  <div class="search-box mb-12">
    <input type="text" placeholder="Search customer or reward…" oninput="filterTable('rc-tb',this.value,[0,1])">
  </div>
  <?php if (!$redemptions): ?>
    <div class="empty"><div class="empty-icon">🏆</div><p>No reward claims yet.</p></div>
  <?php else: ?>
  <div class="table-wrap"><table>
    <thead><tr><th>Customer</th><th>Reward</th><th>Points</th><th>Time</th></tr></thead>
    <tbody id="rc-tb">
    <?php foreach ($redemptions as $r): ?>
      <tr>
        <td><strong><?= e($r['customer']) ?></strong></td>
        <td><?= rewardEmoji($r['reward']) ?> <?= e($r['reward']) ?></td>
        <td><span class="chip chip-error" style="color:var(--error);background:var(--error-bg);border:1px solid rgba(196,100,90,.3)">-<?= number_format((int)$r['points_spent']) ?></span></td>
        <td><?= date('d M Y H:i',strtotime($r['created_at'])) ?></td>
      </tr>
    <?php endforeach; ?>
    </tbody>
  </table></div>
  <?php endif; ?>
</section>
</div>

<!-- ── TOP MEMBERS TAB ── -->
<div id="tab-top-members" class="tab-panel">
<section class="panel">
  <h2>⭐ Top 5 Members</h2>
  <?php if (!$topMembers): ?>
    <div class="empty"><div class="empty-icon">⭐</div><p>No members yet.</p></div>
  <?php else: ?>
  <?php $medals=['🥇','🥈','🥉','4️⃣','5️⃣']; ?>
  <div style="display:flex;flex-direction:column;gap:9px">
    <?php foreach ($topMembers as $i=>$m): $t=getTier((int)$m['points_balance']); ?>
    <div class="top-row <?= $i===0?'rank-1':'' ?>">
      <span class="medal"><?= $medals[$i]??($i+1) ?></span>
      <div class="avatar av-md <?= avatarClass($m['name']) ?>"><?= avatarInitials($m['name']) ?></div>
      <div style="flex:1"><div style="font-weight:600;font-size:.9rem;color:var(--text)"><?= e($m['name']) ?></div><div style="font-size:.78rem;color:var(--text-muted)"><?= e($m['email']) ?></div></div>
      <span class="tier-badge <?= $t['class'] ?>"><?= $t['icon'] ?> <?= $t['name'] ?></span>
      <span class="points-pill"><?= number_format((int)$m['points_balance']) ?> pts</span>
    </div>
    <?php endforeach; ?>
  </div>
  <?php endif; ?>
</section>
</div>

<?php
/* ═══════════════════════════════════════════════════════════
   CUSTOMER DASHBOARD
═══════════════════════════════════════════════════════════ */
elseif ($page === 'dashboard'):
  $account=requireLogin();
  $bq=$pdo->prepare('SELECT points_balance FROM users WHERE id=?'); $bq->execute([$account['id']]); $balance=(int)$bq->fetchColumn();
  $allRewards=$pdo->query('SELECT id,name,description,points_cost,stock FROM rewards WHERE active=1 AND stock>0 ORDER BY points_cost')->fetchAll();
  $lq=$pdo->prepare('SELECT delta,reason,created_at FROM points_ledger WHERE user_id=? ORDER BY created_at DESC LIMIT 20'); $lq->execute([$account['id']]); $ledger=$lq->fetchAll();
  $_SESSION['user']['points_balance']=$balance;
  $tier=getTier($balance); $pct=tierPct($balance,$tier);
  $earnQ=$pdo->prepare('SELECT COALESCE(SUM(delta),0) FROM points_ledger WHERE user_id=? AND delta>0'); $earnQ->execute([$account['id']]); $earned=(int)$earnQ->fetchColumn();
  $codesCntQ=$pdo->prepare('SELECT COUNT(*) FROM reward_codes WHERE redeemed_by=?'); $codesCntQ->execute([$account['id']]); $codesCnt=(int)$codesCntQ->fetchColumn();
  $rwCntQ=$pdo->prepare('SELECT COUNT(*) FROM reward_redemptions WHERE user_id=?'); $rwCntQ->execute([$account['id']]); $rwCnt=(int)$rwCntQ->fetchColumn();
  // 7-day chart data for customer
  $custDaily=$pdo->prepare("SELECT DATE(created_at) AS day,COALESCE(SUM(delta),0) AS total FROM points_ledger WHERE user_id=? AND delta>0 AND created_at>=NOW()-INTERVAL 7 DAY GROUP BY DATE(created_at) ORDER BY day ASC");
  $custDaily->execute([$account['id']]); $custDailyData=$custDaily->fetchAll(PDO::FETCH_KEY_PAIR);
?>

<div class="page-hdr">
  <div>
    <h1>Welcome, <?= e(explode(' ',$account['name'])[0]) ?>!</h1>
    <p>Your loyalty rewards dashboard — <?= date('l, d M Y') ?></p>
  </div>
  <div class="page-hdr-actions">
    <a href="index.php?page=profile" class="button btn-ghost btn-sm">👤 Profile</a>
    <a href="index.php?page=leaderboard" class="button btn-ghost btn-sm">🏆 Leaderboard</a>
  </div>
</div>

<!-- Balance Hero -->
<div class="balance-card">
  <div class="balance-card-left">
    <div class="balance-label">Your Points Balance</div>
    <div class="balance-amount" data-count="<?= $balance ?>"><?= number_format($balance) ?><span class="balance-unit">pts</span></div>
    <span class="tier-badge <?= $tier['class'] ?>"><?= $tier['icon'] ?> <?= $tier['name'] ?> Member</span>
  </div>
  <div class="balance-card-right">
    <?php if ($tier['next']): ?>
    <div class="tier-progress-wrap">
      <div class="tier-progress-labels"><span>→ <?= $tier['next'] ?></span><span><?= $pct ?>%</span></div>
      <div class="tier-bar-bg"><div class="tier-bar-fill" style="width:<?= $pct ?>%"></div></div>
      <div class="tier-next-hint mt-4"><?= number_format($tier['next_at']-$balance) ?> more points needed</div>
    </div>
    <?php else: ?>
    <div style="text-align:center;padding:14px"><div style="font-size:1.8rem">💎</div><div style="font-size:.78rem;color:var(--text-muted);margin-top:5px">Top tier reached!</div></div>
    <?php endif; ?>
  </div>
</div>

<!-- Mini stats -->
<div class="stats mb-20">
  <div class="stat s-sage"><div class="stat-icon">📦</div><strong><?= $codesCnt ?></strong><small>Codes Used</small></div>
  <div class="stat s-amber" style="animation-delay:.05s"><div class="stat-icon">⬆️</div><strong><?= number_format($earned) ?></strong><small>Total Earned</small></div>
  <div class="stat s-sage" style="animation-delay:.1s"><div class="stat-icon">🎁</div><strong><?= $rwCnt ?></strong><small>Rewards Claimed</small></div>
  <div class="stat s-slate" style="animation-delay:.15s"><div class="stat-icon">🏅</div><strong><?= count($allRewards) ?></strong><small>Rewards Available</small></div>
</div>

<!-- Quick actions -->
<div class="quick-actions mb-20">
  <a class="quick-action" href="#redeem-section"><div class="qa-icon">📦</div><div class="qa-label">Add Code</div></a>
  <a class="quick-action" href="#rewards-section"><div class="qa-icon">🎁</div><div class="qa-label">Rewards</div></a>
  <a class="quick-action" href="#activity-section"><div class="qa-icon">📊</div><div class="qa-label">Activity</div></a>
  <a class="quick-action" href="index.php?page=leaderboard"><div class="qa-icon">🏆</div><div class="qa-label">Leaderboard</div></a>
</div>

<div class="grid" style="margin-top:0">
  <!-- Redeem code -->
  <section class="panel panel-sage" id="redeem-section">
    <h2>📦 Redeem a Product Code</h2>
    <p style="margin-bottom:14px;font-size:.88rem">Find the unique code inside your product box and enter it below.</p>
    <form method="post" class="stack" id="redeem-form">
      <?= formToken() ?><input type="hidden" name="action" value="redeem_code">
      <div class="code-input-row">
        <input name="code" id="code-inp" placeholder="CL-0123456789ABCDEF" maxlength="19" required autocomplete="off"
               style="font-family:'Space Grotesk',monospace;font-size:.95rem;letter-spacing:.07em;text-transform:uppercase"
               oninput="fmtCode(this)">
        <button type="submit" class="btn-sage">Add Points →</button>
      </div>
      <p style="font-size:.77rem;margin:0;color:var(--text-muted)">💡 Format: CL-XXXXXXXXXXXXXXXX (case-insensitive)</p>
    </form>

    <!-- Points calculator -->
    <div class="calc-wrap mt-16">
      <h3 style="font-size:.82rem;text-transform:uppercase;letter-spacing:.06em;color:var(--text-muted);margin-bottom:10px">🧮 Points Calculator</h3>
      <label style="text-transform:none;letter-spacing:0;font-size:.84rem;font-weight:500;color:var(--text-soft)">
        If each code gives
        <input type="number" id="calc-pts" value="10" min="1" style="display:inline-block;width:70px;margin:0 6px;padding:5px 8px;font-size:.88rem" oninput="calcCodes()"> points,
        how many codes to reach my next tier?
      </label>
      <div class="calc-result" id="calc-out">—</div>
      <div style="font-size:.78rem;color:var(--text-muted);margin-top:4px" id="calc-hint"></div>
    </div>
  </section>

  <!-- Activity chart -->
  <section class="panel" id="activity-section">
    <div class="sec-hdr"><h2>📈 My Activity — Last 7 Days</h2></div>
    <div class="chart-wrap"><canvas id="cust-chart"></canvas></div>
    <script>
    (function(){
      var stored=<?php
        $out=[];
        for($d=6;$d>=0;$d--){$day=date('Y-m-d',strtotime("-$d days"));$out[]=intval($custDailyData[$day]??0);}
        echo json_encode($out);
      ?>;
      var labels=<?php $l=[];for($d=6;$d>=0;$d--)$l[]=date('D',strtotime("-$d days"));echo json_encode($l);?>;
      var c=document.getElementById('cust-chart');if(!c)return;
      var ctx=c.getContext('2d');
      var w=c.parentElement.clientWidth,h=160;
      c.width=w*devicePixelRatio;c.height=h*devicePixelRatio;
      ctx.scale(devicePixelRatio,devicePixelRatio);
      c.style.width=w+'px';c.style.height=h+'px';
      var max=Math.max.apply(null,stored)||1;
      var pad={l:10,r:10,t:14,b:30};
      var gw=w-pad.l-pad.r,gh=h-pad.t-pad.b;
      var n=stored.length;
      // line chart
      ctx.strokeStyle='rgba(200,144,58,0.6)';ctx.lineWidth=2;ctx.beginPath();
      var grd=ctx.createLinearGradient(0,pad.t,0,pad.t+gh);
      grd.addColorStop(0,'rgba(200,144,58,0.25)');grd.addColorStop(1,'rgba(200,144,58,0)');
      stored.forEach(function(v,i){
        var x=pad.l+gw/(n-1)*i,y=pad.t+gh-gh*(v/max);
        i===0?ctx.moveTo(x,y):ctx.lineTo(x,y);
      });
      ctx.stroke();
      // fill
      ctx.lineTo(pad.l+gw,pad.t+gh);ctx.lineTo(pad.l,pad.t+gh);ctx.closePath();
      ctx.fillStyle=grd;ctx.fill();
      // dots
      stored.forEach(function(v,i){
        var x=pad.l+gw/(n-1)*i,y=pad.t+gh-gh*(v/max);
        ctx.beginPath();ctx.arc(x,y,4,0,Math.PI*2);
        ctx.fillStyle='rgba(200,144,58,.9)';ctx.fill();
        ctx.fillStyle='rgba(125,114,96,.8)';ctx.font='9px Inter';ctx.textAlign='center';
        ctx.fillText(labels[i],x,pad.t+gh+18);
        if(v>0){ctx.fillStyle='rgba(220,195,140,.7)';ctx.fillText(v,x,y-7);}
      });
    })();
    </script>
  </section>
</div>

<!-- Rewards -->
<section class="panel mt-20" id="rewards-section">
  <div class="sec-hdr">
    <h2>🎁 Available Rewards</h2>
    <span style="font-size:.8rem;color:var(--text-muted)"><?= count($allRewards) ?> available</span>
  </div>
  <!-- Filter bar -->
  <div class="filter-row">
    <button class="filter-btn active" onclick="filterRewards('all',this)">All</button>
    <button class="filter-btn" onclick="filterRewards('unlocked',this)">✓ Can Claim</button>
    <button class="filter-btn" onclick="filterRewards('locked',this)">🔒 Locked</button>
  </div>
  <?php if (!$allRewards): ?>
    <div class="empty"><div class="empty-icon">🎁</div><p>No rewards available right now. Keep earning!</p></div>
  <?php else: ?>
  <div class="rewards-grid" id="rewards-grid">
    <?php foreach ($allRewards as $i=>$rw):
      $can=$balance>=(int)$rw['points_cost'];
      $need=(int)$rw['points_cost']-$balance;
    ?>
    <div class="reward-card <?= $can?'unlocked':'locked' ?>" data-status="<?= $can?'unlocked':'locked' ?>" style="animation-delay:<?= $i*0.05 ?>s">
      <div style="display:flex;align-items:center;gap:9px">
        <div class="reward-icon"><?= rewardEmoji($rw['name']) ?></div>
        <div class="reward-name"><?= e($rw['name']) ?></div>
      </div>
      <?php if ($rw['description']): ?>
        <p class="reward-desc"><?= e($rw['description']) ?></p>
      <?php endif; ?>
      <div class="reward-footer">
        <span class="cost-pill"><?= number_format((int)$rw['points_cost']) ?> pts</span>
        <span class="stock-tag"><?= e($rw['stock']) ?> left</span>
      </div>
      <form method="post">
        <?= formToken() ?>
        <input type="hidden" name="action" value="claim_reward">
        <input type="hidden" name="reward_id" value="<?= e($rw['id']) ?>">
        <button type="submit"
                style="width:100%;<?= $can?'background:linear-gradient(135deg,var(--sage),#3E8068);color:#fff;':'' ?>"
                <?= !$can?'disabled':'' ?>>
          <?= $can ? '✓ Claim Reward' : '🔒 Need '.number_format($need).' more pts' ?>
        </button>
      </form>
    </div>
    <?php endforeach; ?>
  </div>
  <?php endif; ?>
</section>

<!-- Points activity -->
<section class="panel mt-20">
  <div class="sec-hdr">
    <h2>📋 Points History</h2>
    <span style="font-size:.8rem;color:var(--text-muted)">Last 20 transactions</span>
  </div>
  <?php if (!$ledger): ?>
    <div class="empty"><div class="empty-icon">📋</div><p>No activity yet. Redeem a code to get started!</p></div>
  <?php else: ?>
  <div class="ledger-list">
    <?php foreach ($ledger as $e): $pos=(int)$e['delta']>0; ?>
    <div class="ledger-item">
      <div class="ledger-icon <?= $pos?'earn':'spend' ?>"><?= $pos?'⬆️':'⬇️' ?></div>
      <span class="ledger-reason"><?= e($e['reason']) ?></span>
      <span class="ledger-date"><?= date('d M',strtotime($e['created_at'])) ?></span>
      <span class="ledger-delta <?= $pos?'earn':'spend' ?>"><?= $pos?'+':'' ?><?= number_format((int)$e['delta']) ?></span>
    </div>
    <?php endforeach; ?>
  </div>
  <?php endif; ?>
</section>

<?php
/* ═══════════════════════════════════════════════════════════
   HOME / LANDING PAGE
═══════════════════════════════════════════════════════════ */
else:
?>

<!-- Hero -->
<section class="hero">
  <p class="eyebrow">Customer Loyalty Rewards</p>
  <h1>Every box brings you closer to something <em>great</em>.</h1>
  <p>Earn points with every product purchase. Redeem them for exclusive rewards. No fees, no catch — just loyalty, rewarded.</p>
  <div class="hero-actions">
    <a class="button btn-primary" href="index.php?page=register">Join for free →</a>
    <a class="button btn-outline" href="index.php?page=login">Sign in</a>
    <a class="button btn-outline" href="index.php?page=leaderboard">🏆 Leaderboard</a>
  </div>
  <hr class="hero-divider">
  <div class="hero-stats">
    <div class="hstat"><strong>4</strong><small>Reward Tiers</small></div>
    <div class="hstat"><strong>100%</strong><small>Free to Join</small></div>
    <div class="hstat"><strong>∞</strong><small>Points Never Expire</small></div>
    <div class="hstat"><strong>Instant</strong><small>Code Redemption</small></div>
  </div>
</section>

<!-- How it works -->
<div class="mt-32">
  <p class="section-title">How it <span>works</span></p>
  <div class="step-cards">
    <div class="step-card"><div class="step-num">📝</div><h3>1. Create an Account</h3><p>Sign up for free in seconds. No credit card required.</p></div>
    <div class="step-card" style="animation-delay:.08s"><div class="step-num">📦</div><h3>2. Find Your Code</h3><p>Look inside any product box for your unique loyalty code.</p></div>
    <div class="step-card" style="animation-delay:.16s"><div class="step-num">◈</div><h3>3. Earn Points</h3><p>Enter the code on your dashboard to instantly add points to your balance.</p></div>
    <div class="step-card" style="animation-delay:.24s"><div class="step-num">🏆</div><h3>4. Claim Rewards</h3><p>Spend your points on exclusive rewards — vouchers, gifts, and more.</p></div>
  </div>
</div>

<!-- Tier showcase -->
<div class="mt-32">
  <p class="section-title">Loyalty <span>Tiers</span></p>
  <div class="tier-cards">
    <div class="tier-card" style="border-color:rgba(166,123,82,.35)"><div class="tc-icon">🥉</div><h3 style="color:var(--bronze)">Bronze</h3><p>0 – 499 pts</p></div>
    <div class="tier-card" style="border-color:rgba(154,170,187,.3)" ><div class="tc-icon">🥈</div><h3 style="color:var(--silver)">Silver</h3><p>500 – 1,999 pts</p></div>
    <div class="tier-card" style="border-color:rgba(200,169,58,.35)" ><div class="tc-icon">🥇</div><h3 style="color:var(--gold)">Gold</h3><p>2,000 – 4,999 pts</p></div>
    <div class="tier-card" style="border-color:rgba(142,180,212,.3)" ><div class="tc-icon">💎</div><h3 style="color:var(--diamond)">Diamond</h3><p>5,000+ pts</p></div>
  </div>
</div>

<!-- FAQ -->
<div class="mt-32">
  <p class="section-title">Frequently Asked <span>Questions</span></p>
  <div class="faq-list" id="faq">
    <?php $faqs=[
      ['How do I get a code?','Each product box from the factory contains a unique one-time code printed inside. Find it, enter it on your dashboard, and the points will be added instantly.'],
      ['Do points expire?','No — your BoxPoints never expire. Keep earning at your own pace.'],
      ['Can I use my points for any reward?','You can claim any reward that your current points balance can cover. Some rewards are limited in stock, so claim yours before they run out.'],
      ['What are the loyalty tiers?','There are four tiers: Bronze (0–499), Silver (500–1,999), Gold (2,000–4,999), and Diamond (5,000+). Tiers unlock higher-value rewards.'],
      ['How do I contact support?','Reach out to the product factory directly for reward collection or delivery. For account issues, contact the programme administrator.'],
    ]; foreach ($faqs as $fi=>$fq): ?>
    <div class="faq-item" id="faq-<?= $fi ?>">
      <div class="faq-q" onclick="toggleFaq(<?= $fi ?>)" role="button" tabindex="0" onkeydown="if(event.key==='Enter')toggleFaq(<?= $fi ?>)">
        <?= e($fq[0]) ?><span class="faq-arrow">▾</span>
      </div>
      <div class="faq-a"><?= e($fq[1]) ?></div>
    </div>
    <?php endforeach; ?>
  </div>
</div>

<p class="setup-link mt-24"><a href="index.php?page=setup">First-time owner setup</a></p>

<?php endif; ?>
</main>

<footer>
  BoxPoints &nbsp;·&nbsp; Customer Loyalty Rewards &nbsp;·&nbsp; &copy; <?= date('Y') ?>
  &nbsp;·&nbsp; <a href="index.php?page=leaderboard">Leaderboard</a>
</footer>

<!-- Back to top -->
<button id="back-top" onclick="window.scrollTo({top:0,behavior:'smooth'})" title="Back to top" aria-label="Back to top">↑</button>

<!-- Toast container -->
<div id="toast-wrap"></div>

<!-- ══ JAVASCRIPT ══════════════════════════════════════════ -->
<script>
/* ── Tabs ─────────────────────────────────────────────── */
function switchTab(id,btn){
  document.querySelectorAll('.tab-panel').forEach(p=>p.classList.remove('active'));
  document.querySelectorAll('.tab-btn').forEach(b=>b.classList.remove('active'));
  var el=document.getElementById('tab-'+id); if(el)el.classList.add('active');
  if(btn)btn.classList.add('active');
}

/* ── Table filter ─────────────────────────────────────── */
function filterTable(id,q,cols){
  q=q.toLowerCase();
  document.getElementById(id)?.querySelectorAll('tr').forEach(r=>{
    var txt=Array.from(r.querySelectorAll('td')).filter((_,i)=>!cols||cols.includes(i)).map(td=>td.textContent.toLowerCase()).join(' ');
    r.style.display=txt.includes(q)?'':'none';
  });
}

/* ── Copy codes ───────────────────────────────────────── */
function copyAllCodes(){
  var pre=document.getElementById('codes-out'); if(!pre)return;
  navigator.clipboard.writeText(pre.textContent.trim()).then(()=>{
    showToast('All codes copied to clipboard!','success');
  });
}

/* ── Download codes ───────────────────────────────────── */
function downloadCodes(){
  var pre=document.getElementById('codes-out'); if(!pre)return;
  var a=document.createElement('a');
  a.href='data:text/plain;charset=utf-8,'+encodeURIComponent(pre.textContent.trim());
  a.download='boxpoints-codes-'+Date.now()+'.txt'; a.click();
  showToast('Codes downloaded!','success');
}

/* ── Toast ────────────────────────────────────────────── */
function showToast(msg,type){
  var wrap=document.getElementById('toast-wrap'); if(!wrap)return;
  var t=document.createElement('div');
  t.className='toast'+(type?' t-'+type:'');
  t.innerHTML='<span class="toast-ic">'+(type==='success'?'✓':'ℹ')+'</span> '+msg;
  wrap.appendChild(t);
  setTimeout(()=>{t.style.animation='toastIn .3s ease reverse both';setTimeout(()=>t.remove(),300);},3200);
}

/* ── Code formatter ───────────────────────────────────── */
function fmtCode(el){
  var v=el.value.toUpperCase().replace(/[^A-Z0-9\-]/g,'');
  if(v.startsWith('CL')&&!v.startsWith('CL-')) v='CL-'+v.slice(2);
  if(v.length>19) v=v.slice(0,19);
  el.value=v;
}

/* ── Reward filter ────────────────────────────────────── */
function filterRewards(type,btn){
  document.querySelectorAll('.filter-btn').forEach(b=>b.classList.remove('active'));
  if(btn)btn.classList.add('active');
  document.querySelectorAll('#rewards-grid .reward-card').forEach(c=>{
    if(type==='all') c.style.display='';
    else c.style.display=c.dataset.status===type?'':'none';
  });
}

/* ── Points calculator ────────────────────────────────── */
function calcCodes(){
  var ptsPerCode=parseInt(document.getElementById('calc-pts')?.value)||10;
  var balance=<?= $balance ?? 0 ?>;
  var tier=<?= json_encode($tier ?? ['next_at'=>null,'next'=>null]) ?>;
  var out=document.getElementById('calc-out');
  var hint=document.getElementById('calc-hint');
  if(!out)return;
  if(!tier.next_at){out.textContent='Max tier reached! 💎';if(hint)hint.textContent='';return;}
  var needed=Math.max(0,tier.next_at-balance);
  if(needed===0){out.textContent='You\'re already there!';if(hint)hint.textContent='';return;}
  var codes=Math.ceil(needed/ptsPerCode);
  out.textContent=codes+' code'+(codes!==1?'s':'');
  if(hint)hint.textContent='to earn '+needed+' more points and reach '+tier.next;
}
document.addEventListener('DOMContentLoaded',calcCodes);

/* ── Password strength ────────────────────────────────── */
var pwdEl=document.getElementById('reg-pwd');
if(pwdEl){
  pwdEl.addEventListener('input',function(){
    var v=this.value,meter=document.getElementById('pwd-meter');
    var fill=document.getElementById('pwd-fill'),lbl=document.getElementById('pwd-lbl');
    if(!meter)return;
    meter.style.display=v.length?'block':'none';
    var s=0;
    if(v.length>=10)s++;if(v.length>=14)s++;
    if(/[A-Z]/.test(v))s++;if(/[0-9]/.test(v))s++;if(/[^A-Za-z0-9]/.test(v))s++;
    var pct=(s/5*100)+'%';
    var clr=['#C4645A','#C8903A','#C8A93A','#5D9E82','#7A93C4'][s-1]||'#C4645A';
    var txt=['Very weak','Weak','Fair','Strong','Very strong'][s-1]||'Too short';
    fill.style.width=pct;fill.style.background=clr;
    lbl.textContent=txt;lbl.style.color=clr;
  });
}

/* ── FAQ accordion ────────────────────────────────────── */
function toggleFaq(i){
  var item=document.getElementById('faq-'+i); if(!item)return;
  var isOpen=item.classList.contains('open');
  document.querySelectorAll('.faq-item.open').forEach(el=>el.classList.remove('open'));
  if(!isOpen)item.classList.add('open');
}

/* ── Auto-dismiss flash ───────────────────────────────── */
var flash=document.getElementById('flash-msg');
if(flash)setTimeout(()=>{flash.style.transition='opacity .5s,transform .5s';flash.style.opacity='0';flash.style.transform='translateY(-8px)';setTimeout(()=>flash.remove(),500);},5500);

/* ── Back to top ──────────────────────────────────────── */
var btt=document.getElementById('back-top');
if(btt){window.addEventListener('scroll',()=>{btt.classList.toggle('show',window.scrollY>300)},{ passive:true });}

/* ── Topbar scroll ────────────────────────────────────── */
window.addEventListener('scroll',function(){
  var tb=document.querySelector('.topbar');if(!tb)return;
  tb.style.background=window.scrollY>24?'rgba(26,24,20,0.97)':'rgba(26,24,20,0.88)';
},{passive:true});

/* ── Number counter animation ─────────────────────────── */
function animCount(el){
  var target=parseInt(el.dataset.count)||0;
  if(!target)return;
  var start=performance.now(),dur=1100;
  var inner=el.innerHTML;var span=inner.match(/<span[^>]*>.*?<\/span>/);
  function step(now){
    var p=Math.min((now-start)/dur,1),ease=1-Math.pow(1-p,3);
    el.innerHTML=Math.round(ease*target).toLocaleString()+(span?span[0]:'');
    if(p<1)requestAnimationFrame(step);
  }
  requestAnimationFrame(step);
}
var io=new IntersectionObserver(entries=>{
  entries.forEach(e=>{if(e.isIntersecting){animCount(e.target);io.unobserve(e.target);}});
},{threshold:.4});
document.querySelectorAll('[data-count]').forEach(el=>io.observe(el));

/* ── Stagger step cards ───────────────────────────────── */
document.querySelectorAll('.step-card,.tier-card').forEach((c,i)=>{c.style.animationDelay=(i*.08)+'s'});

/* ── Form loading state ───────────────────────────────── */
document.querySelectorAll('form').forEach(f=>{
  f.addEventListener('submit',function(){
    var btn=this.querySelector('button[type=submit]');
    if(btn&&!btn.disabled){btn.style.opacity='.6';btn.textContent='Please wait…';}
  });
});
</script>
</body>
</html>
