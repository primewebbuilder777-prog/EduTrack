<?php

session_start();
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['login'])) {
    require_once __DIR__ . '/logic/connection.php';
    
    $user = filter_var($_POST['username'], FILTER_SANITIZE_FULL_SPECIAL_CHARS);
    $pass = $_POST['password'];

    $stmt = $conn->prepare("SELECT id, username, password FROM users WHERE username = ? LIMIT 1");
    $stmt->execute([$user]);
    $userData = $stmt->fetch();

    if ($userData && password_verify($pass, $userData['password'])) {
        session_regenerate_id(true);
        $_SESSION['user_id'] = $userData['id'];
        $_SESSION['username'] = $userData['username'];
        header("Location: dashboard.php");
        exit();
    } else {
        $error = "Invalid credentials.";
    }
}
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Login | SOFTWITT</title>
    <style>
        /* Base Styles */
        * { box-sizing: border-box; transition: all 0.2s ease; }
        body { 
            background: #f3f4f6; 
            background-image: radial-gradient(#e5e7eb 1px, transparent 1px);
            background-size: 20px 20px;
            margin: 0; 
            padding: 0; 
            font-family: system-ui, -apple-system, sans-serif; 
            display: flex;
            align-items: center;
            justify-content: center;
            min-height: 100vh;
        }

        /* Card Style */
        .login-card {
            background: #ffffff;
            width: 100%;
            max-width: 400px;
            padding: 2.5rem;
            border-radius: 1.5rem;
            border: 1px solid rgba(0,0,0,0.05);
            box-shadow: 0 20px 25px -5px rgba(0, 0, 0, 0.1), 0 10px 10px -5px rgba(0, 0, 0, 0.04);
        }

        /* Brand Icon */
        .brand-container {
            text-align: center;
            margin-bottom: 2rem;
        }
        .icon-box {
            width: 64px;
            height: 64px;
            background: #4f46e5;
            border-radius: 1rem;
            display: flex;
            align-items: center;
            justify-content: center;
            margin: 0 auto 1rem;
            box-shadow: 0 10px 15px -3px rgba(79, 70, 229, 0.4);
        }

        /* Typography */
        h1 { color: #111827; font-size: 1.5rem; font-weight: 800; margin: 0; letter-spacing: -0.025em; }
        .subtitle { color: #6b7280; font-size: 0.75rem; font-weight: 600; text-transform: uppercase; letter-spacing: 0.05em; margin-top: 0.5rem; }

        /* Form Elements */
        .form-group { margin-bottom: 1.5rem; }
        label { display: block; font-size: 0.875rem; font-weight: 600; color: #374151; margin-bottom: 0.5rem; margin-left: 0.25rem; }
        
        input {
            width: 100%;
            padding: 0.75rem 1rem;
            background: #f9fafb;
            border: 1px solid #d1d5db;
            border-radius: 0.75rem;
            font-size: 0.95rem;
            outline: none;
        }
        input:focus {
            border-color: #4f46e5;
            background: #fff;
            box-shadow: 0 0 0 4px rgba(79, 70, 229, 0.1);
        }

        /* Password Wrapper */
        .password-wrapper { position: relative; }
        .toggle-btn {
            position: absolute;
            right: 10px;
            top: 50%;
            transform: translateY(-50%);
            background: none;
            border: none;
            cursor: pointer;
            color: #9ca3af;
            padding: 5px;
        }
        .toggle-btn:hover { color: #4f46e5; }

        /* Error Message */
        .error-box {
            background: #fef2f2;
            color: #b91c1c;
            padding: 0.75rem;
            border-radius: 0.75rem;
            font-size: 0.875rem;
            text-align: center;
            margin-bottom: 1.5rem;
            border: 1px solid #fecaca;
        }

        /* Button */
        .login-btn {
            width: 100%;
            background: #4f46e5;
            color: white;
            padding: 0.875rem;
            border: none;
            border-radius: 0.75rem;
            font-size: 1rem;
            font-weight: 700;
            cursor: pointer;
            box-shadow: 0 4px 6px -1px rgba(79, 70, 229, 0.2);
        }
        .login-btn:hover { background: #4338ca; transform: translateY(-1px); box-shadow: 0 10px 15px -3px rgba(79, 70, 229, 0.3); }
        .login-btn:active { transform: scale(0.98); }

        .footer-text { text-align: center; margin-top: 2rem; font-size: 0.75rem; color: #9ca3af; font-weight: 600; }
        .footer-text span { color: #4f46e5; }

        /* Eye Animation */
        @keyframes blink { 0%, 90%, 100% { opacity: 1; } 95% { opacity: 0.3; } }
        .animate-blink { animation: blink 3s infinite; }
    </style>
</head>
<body>

    <div class="login-card">
        <div class="brand-container">
            <div class="icon-box">
                <svg width="32" height="32" viewBox="0 0 24 24" fill="none" stroke="white" stroke-width="2.5" stroke-linecap="round" stroke-linejoin="round">
                    <path d="M12 22s8-4 8-10V5l-8-3-8 3v7c0 6 8 10 8 10z"></path>
                </svg>
            </div>
            <h1>Welcome Back</h1>
            <p class="subtitle">School Management System</p>
        </div>

        <?php if(isset($error)): ?>
            <div class="error-box">
                <?php echo $error; ?>
            </div>
        <?php endif; ?>

        <form method="POST">
            <div class="form-group">
                <label>Username</label>
                <input type="text" name="username" required placeholder="Enter username">
            </div>

            <div class="form-group">
                <label>Password</label>
                <div class="password-wrapper">
                    <input type="password" id="passwordField" name="password" required placeholder="••••••••">
                    <button type="button" onclick="togglePassword()" class="toggle-btn">
                        <svg id="eyeIcon" width="20" height="20" fill="none" stroke="currentColor" stroke-width="2">
                            <g class="animate-blink">
                                <path d="M1 12s4-8 11-8 11 8 11 8-4 8-11 8-11-8-11-8z"></path>
                                <circle cx="12" cy="12" r="3"></circle>
                            </g>
                        </svg>
                    </button>
                </div>
            </div>

            <button type="submit" name="login" class="login-btn">
                Sign In to Dashboard
            </button>
        </form>

        <div class="footer-text">
            POWERED BY <span><i>SOFTWITT</i></span>
        </div>
    </div>

    <script>
        function togglePassword() {
            const field = document.getElementById('passwordField');
            const icon = document.getElementById('eyeIcon');
            
            if (field.type === 'password') {
                field.type = 'text';
                icon.innerHTML = '<path d="M17.94 17.94A10.07 10.07 0 0 1 12 20c-7 0-11-8-11-8a18.45 18.45 0 0 1 5.06-5.94M9.9 4.24A9.12 9.12 0 0 1 12 4c7 0 11 8 11 8a18.5 18.5 0 0 1-2.16 3.19m-6.72-1.07a3 3 0 1 1-4.24-4.24"></path><line x1="1" y1="1" x2="23" y2="23"></line>';
            } else {
                field.type = 'password';
                icon.innerHTML = '<g class="animate-blink"><path d="M1 12s4-8 11-8 11 8 11 8-4 8-11 8-11-8-11-8z"></path><circle cx="12" cy="12" r="3"></circle></g>';
            }
        }
    </script>
</body>
</html>