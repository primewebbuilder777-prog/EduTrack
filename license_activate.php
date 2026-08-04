<?php
// license_activate.php  —  License / Activation Page
// Root folder main rakho (same level as dashboard.php, login.php)

session_start();
require_once __DIR__ . '/logic/license.php';

$reason    = $_GET['reason'] ?? 'expired';
$msg       = '';
$msg_type  = '';
$fp        = lic_fingerprint();
$mac       = lic_get_mac();
$lic_data  = lic_check();

// ── Handle activation POST ────────────────────────────────────────────────
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['act_code'])) {
    $code   = strtoupper(trim($_POST['act_code']));
    $result = lic_activate($code);
    if ($result['success']) {
        $msg      = $result['msg'];
        $msg_type = 'success';
        // Redirect to login after 2s
        header("Refresh: 2; url=login.php");
    } else {
        $msg      = $result['msg'];
        $msg_type = 'error';
    }
}

// ── Reason messages ───────────────────────────────────────────────────────
$reason_labels = [
    'expired'          => '⏰ Trial ختم ہو گیا — Activation Code درکار ہے',
    'machine_mismatch' => '🔒 یہ Software صرف اصل machine پر چلے گا',
    'tamper'           => '⚠️ License file tamper ہوئی — دوبارہ activate کریں',
];
$reason_text = $reason_labels[$reason] ?? '🔒 License Expired';
?>
<!DOCTYPE html>
<html lang="ur" dir="rtl">
<head>
<meta charset="UTF-8">
<meta name="viewport" content="width=device-width,initial-scale=1">
<title>License Activation — Your School Name</title>
<style>
*{box-sizing:border-box;margin:0;padding:0;}
body{
    font-family:"Segoe UI",system-ui,sans-serif;
    background:linear-gradient(135deg,#0f172a 0%,#1e3a5f 100%);
    min-height:100vh;display:flex;align-items:center;
    justify-content:center;padding:20px;
}
.wrap{width:100%;max-width:480px;}
.logo{text-align:center;margin-bottom:24px;}
.logo h1{color:#fff;font-size:22px;font-weight:800;letter-spacing:-.5px;}
.logo p{color:#94a3b8;font-size:13px;margin-top:4px;}
.card{background:#fff;border-radius:20px;overflow:hidden;
      box-shadow:0 20px 60px rgba(0,0,0,.4);}
.card-top{
    background:linear-gradient(135deg,#dc2626,#b91c1c);
    padding:28px 32px;text-align:center;
}
.lock-icon{font-size:48px;margin-bottom:10px;}
.card-top h2{color:#fff;font-size:18px;font-weight:800;}
.card-top p{color:#fca5a5;font-size:13px;margin-top:6px;line-height:1.5;}
.card-body{padding:28px 32px;}

/* Machine Info */
.machine-info{
    background:#f8fafc;border:1px solid #e2e8f0;border-radius:10px;
    padding:14px 18px;margin-bottom:22px;
}
.machine-info h3{font-size:11px;font-weight:800;text-transform:uppercase;
    letter-spacing:.7px;color:#64748b;margin-bottom:10px;}
.info-row{display:flex;justify-content:space-between;align-items:center;
    margin-bottom:6px;font-size:12.5px;}
.info-row:last-child{margin-bottom:0;}
.info-label{color:#64748b;font-weight:600;}
.info-val{font-family:'Consolas','Courier New',monospace;
    background:#e2e8f0;padding:2px 10px;border-radius:5px;
    color:#1e293b;font-size:11.5px;font-weight:700;
    user-select:all;cursor:copy;}
.copy-note{font-size:11px;color:#94a3b8;margin-top:8px;text-align:center;}

/* Form */
.form-group{margin-bottom:18px;}
.form-group label{display:block;font-size:12px;font-weight:700;
    color:#374151;margin-bottom:6px;text-align:right;}
.form-group input{
    width:100%;padding:13px 16px;border:2px solid #e2e8f0;
    border-radius:10px;font-size:15px;font-family:'Consolas','Courier New',monospace;
    font-weight:700;letter-spacing:2px;text-align:center;text-transform:uppercase;
    transition:border-color .2s;color:#1e293b;
    background:#f8fafc;
    direction:ltr;
}
.form-group input:focus{outline:none;border-color:#2563eb;background:#fff;}
.form-group input::placeholder{letter-spacing:1px;color:#cbd5e1;font-size:13px;}

.btn-activate{
    width:100%;padding:14px;background:linear-gradient(135deg,#1d4ed8,#2563eb);
    color:#fff;border:none;border-radius:10px;font-size:15px;font-weight:800;
    cursor:pointer;transition:transform .1s,box-shadow .2s;
    box-shadow:0 4px 15px rgba(37,99,235,.4);
    display:flex;align-items:center;justify-content:center;gap:8px;
}
.btn-activate:hover{transform:translateY(-1px);box-shadow:0 6px 20px rgba(37,99,235,.5);}
.btn-activate:active{transform:translateY(0);}

/* Messages */
.msg{border-radius:10px;padding:12px 16px;margin-bottom:16px;
     font-size:13px;font-weight:600;text-align:center;}
.msg.success{background:#dcfce7;color:#166534;border:1px solid #bbf7d0;}
.msg.error{background:#fee2e2;color:#991b1b;border:1px solid #fecaca;}

/* Steps */
.steps{margin-top:22px;border-top:1px solid #e2e8f0;padding-top:18px;}
.steps h3{font-size:12px;font-weight:800;text-transform:uppercase;
    letter-spacing:.7px;color:#64748b;margin-bottom:12px;text-align:center;}
.step{display:flex;align-items:flex-start;gap:12px;margin-bottom:10px;
      direction:rtl;}
.step-num{width:24px;height:24px;background:#dbeafe;color:#1d4ed8;
    border-radius:50%;font-size:12px;font-weight:800;flex-shrink:0;
    display:flex;align-items:center;justify-content:center;}
.step-text{font-size:12.5px;color:#475569;line-height:1.5;padding-top:3px;}
.step-text strong{color:#1e293b;}

/* Trial status */
.trial-badge{
    background:#fef3c7;border:1px solid #fde68a;border-radius:10px;
    padding:10px 16px;margin-bottom:18px;text-align:center;
    font-size:13px;color:#92400e;font-weight:700;
}

footer{text-align:center;margin-top:20px;color:#94a3b8;font-size:11px;}
</style>
</head>
<body>
<div class="wrap">

  <div class="logo">
    <h1>🏫 Your School Name</h1>
    <p>License Activation Portal</p>
  </div>

  <div class="card">
    <div class="card-top">
      <div class="lock-icon">🔐</div>
      <h2><?= htmlspecialchars($reason_text) ?></h2>
      <p>System چلانے کے لیے Activation Code ضروری ہے<br>
         نیچے اپنی Machine ID دیکھیں اور developer سے code لیں</p>
    </div>

    <div class="card-body">

      <?php if ($msg): ?>
      <div class="msg <?= $msg_type ?>"><?= htmlspecialchars($msg) ?></div>
      <?php endif; ?>

      <?php if ($lic_data['ok'] ?? false): ?>
      <div class="trial-badge">
        ✅ System چل رہا ہے —
        <?= (bool)($lic_data['trial'] ?? true) ? 'Trial' : 'Activated' ?>
        | <?= $lic_data['days_left'] ?? 0 ?> دن باقی
      </div>
      <?php endif; ?>

      <!-- Machine Info -->
      <div class="machine-info">
        <h3>📱 آپ کی Machine کی معلومات</h3>
        <div class="info-row">
          <span class="info-label">MAC Address:</span>
          <span class="info-val" id="macVal"><?= htmlspecialchars($mac) ?></span>
        </div>
        <div class="info-row">
          <span class="info-label">Machine ID:</span>
          <span class="info-val" id="fpVal"><?= htmlspecialchars(substr($fp, 0, 20)) ?>...</span>
        </div>
        <div class="copy-note">⬆️ یہ معلومات developer کو بھیجیں، code ملے گا</div>
      </div>

      <!-- Activation Form -->
      <form method="POST" action="">
        <div class="form-group">
          <label>Activation Code (Developer سے ملا ہوا)</label>
          <input type="text" name="act_code"
                 placeholder="XXXXX-XXXXX-XXXXX-XXXXX"
                 maxlength="23" required
                 autocomplete="off" spellcheck="false"
                 oninput="this.value=this.value.toUpperCase().replace(/[^A-Z0-9-]/g,'')">
        </div>
        <button type="submit" class="btn-activate">
          🔓 System Activate کریں
        </button>
      </form>

      <!-- Steps -->
      <div class="steps">
        <h3>Activation Process</h3>
        <div class="step">
          <div class="step-num">1</div>
          <div class="step-text">اوپر <strong>MAC Address</strong> copy کریں</div>
        </div>
        <div class="step">
          <div class="step-num">2</div>
          <div class="step-text">Developer کو MAC Address <strong>WhatsApp/SMS</strong> کریں</div>
        </div>
        <div class="step">
          <div class="step-num">3</div>
          <div class="step-text">Payment کے بعد <strong>Activation Code</strong> ملے گا</div>
        </div>
        <div class="step">
          <div class="step-num">4</div>
          <div class="step-text">Code اوپر box میں <strong>paste کریں</strong> اور activate کریں</div>
        </div>
      </div>

    </div>
  </div>

  <footer>
    Your School Name &copy; <?= date('Y') ?> — Unauthorized use prohibited
  </footer>

</div>

<script>
// Auto-format code input as XXXXX-XXXXX-XXXXX-XXXXX
document.querySelector('input[name=act_code]').addEventListener('input', function(e) {
    let v = this.value.replace(/[^A-Z0-9]/g, '');
    let parts = [];
    for (let i = 0; i < v.length && parts.length < 4; i += 5) {
        parts.push(v.substr(i, 5));
    }
    this.value = parts.join('-');
});

// Copy on click
document.querySelectorAll('.info-val').forEach(el => {
    el.title = 'Click to copy';
    el.addEventListener('click', () => {
        navigator.clipboard.writeText(el.textContent).then(() => {
            el.style.background = '#bbf7d0';
            setTimeout(() => el.style.background = '', 1000);
        });
    });
});
</script>
</body>
</html>
