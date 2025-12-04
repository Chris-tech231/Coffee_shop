<?php
session_start();

// Database configuration
$db_host = 'localhost';
$db_name = 'coffee_shop';
$db_user = 'root';
$db_pass = '';

// Create database connection
try {
    $pdo = new PDO("mysql:host=$db_host;dbname=$db_name", $db_user, $db_pass);
    $pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
} catch(PDOException $e) {
    die("Connection failed: " . $e->getMessage());
}

// Handle actions
$action = $_GET['action'] ?? '';

// Authentication actions
switch($action) {
    case 'register':
        if ($_SERVER['REQUEST_METHOD'] === 'POST') {
            $username = trim($_POST['username'] ?? '');
            $password = $_POST['password'] ?? '';
            $confirm_password = $_POST['confirm_password'] ?? '';
            $full_name = trim($_POST['full_name'] ?? '');
            
            if (empty($username) || empty($password) || empty($full_name)) {
                $_SESSION['error'] = "All fields are required!";
            } elseif ($password !== $confirm_password) {
                $_SESSION['error'] = "Passwords do not match!";
            } elseif (strlen($password) < 6) {
                $_SESSION['error'] = "Password must be at least 6 characters!";
            } else {
                // Check if username exists
                $stmt = $pdo->prepare("SELECT id FROM users WHERE username = ?");
                $stmt->execute([$username]);
                if ($stmt->fetch()) {
                    $_SESSION['error'] = "Username already exists!";
                } else {
                    // Insert new user
                    $hashed_password = password_hash($password, PASSWORD_DEFAULT);
                    $stmt = $pdo->prepare("INSERT INTO users (username, password, full_name, created_at) VALUES (?, ?, ?, NOW())");
                    $stmt->execute([$username, $hashed_password, $full_name]);
                    $_SESSION['success'] = "Registration successful! Please login.";
                    header('Location: ' . $_SERVER['PHP_SELF'] . '?page=login');
                    exit;
                }
            }
        }
        break;
        
    case 'login':
        if ($_SERVER['REQUEST_METHOD'] === 'POST') {
            $username = trim($_POST['username'] ?? '');
            $password = $_POST['password'] ?? '';
            
            if (empty($username) || empty($password)) {
                $_SESSION['error'] = "Username and password are required!";
            } else {
                $stmt = $pdo->prepare("SELECT * FROM users WHERE username = ?");
                $stmt->execute([$username]);
                $user = $stmt->fetch(PDO::FETCH_ASSOC);
                
                if ($user && password_verify($password, $user['password'])) {
                    $_SESSION['user_id'] = $user['id'];
                    $_SESSION['username'] = $user['username'];
                    $_SESSION['full_name'] = $user['full_name'];
                    $_SESSION['success'] = "Welcome back, " . $user['full_name'] . "!";
                    header('Location: ' . $_SERVER['PHP_SELF']);
                    exit;
                } else {
                    $_SESSION['error'] = "Invalid username or password!";
                }
            }
        }
        break;
        
    case 'logout':
        session_destroy();
        header('Location: ' . $_SERVER['PHP_SELF'] . '?page=login');
        exit;
}

// Check if user is logged in
$page = $_GET['page'] ?? 'pos';
if (!isset($_SESSION['user_id']) && $page !== 'login' && $page !== 'register') {
    header('Location: ' . $_SERVER['PHP_SELF'] . '?page=login');
    exit;
}

// Initialize cart if not exists
if (!isset($_SESSION['cart'])) {
    $_SESSION['cart'] = [];
}

// POS actions (only for logged in users)
if (isset($_SESSION['user_id'])) {
    switch($action) {
        case 'add_to_cart':
            $product_id = $_POST['product_id'] ?? 0;
            $quantity = $_POST['quantity'] ?? 1;
            
            if ($product_id > 0) {
                if (isset($_SESSION['cart'][$product_id])) {
                    $_SESSION['cart'][$product_id] += $quantity;
                } else {
                    $_SESSION['cart'][$product_id] = $quantity;
                }
            }
            header('Location: ' . $_SERVER['PHP_SELF']);
            exit;
            
        case 'remove_from_cart':
            $product_id = $_GET['id'] ?? 0;
            if (isset($_SESSION['cart'][$product_id])) {
                unset($_SESSION['cart'][$product_id]);
            }
            header('Location: ' . $_SERVER['PHP_SELF']);
            exit;
            
        case 'clear_cart':
            $_SESSION['cart'] = [];
            header('Location: ' . $_SERVER['PHP_SELF']);
            exit;
            
        case 'checkout':
            if (!empty($_SESSION['cart'])) {
                $customer_name = $_POST['customer_name'] ?? 'Walk-in';
                $payment_method = $_POST['payment_method'] ?? 'Cash';
                $amount_paid = floatval($_POST['amount_paid'] ?? 0);
                $order_type = $_POST['order_type'] ?? 'Dine-in';
                $total = 0;
                
                // Calculate total
                foreach ($_SESSION['cart'] as $pid => $qty) {
                    $stmt = $pdo->prepare("SELECT price FROM products WHERE id = ?");
                    $stmt->execute([$pid]);
                    $product = $stmt->fetch();
                    $total += $product['price'] * $qty;
                }
                
                // Calculate change
                $change = $amount_paid - $total;
                
                // Insert order with order_type
                $stmt = $pdo->prepare("INSERT INTO orders (user_id, customer_name, total_amount, payment_method, amount_paid, change_amount, order_type, order_date) VALUES (?, ?, ?, ?, ?, ?, ?, NOW())");
                $stmt->execute([$_SESSION['user_id'], $customer_name, $total, $payment_method, $amount_paid, $change, $order_type]);
                $order_id = $pdo->lastInsertId();
                
                // Insert order items
                foreach ($_SESSION['cart'] as $pid => $qty) {
                    $stmt = $pdo->prepare("SELECT price FROM products WHERE id = ?");
                    $stmt->execute([$pid]);
                    $product = $stmt->fetch();
                    
                    $stmt = $pdo->prepare("INSERT INTO order_items (order_id, product_id, quantity, price) VALUES (?, ?, ?, ?)");
                    $stmt->execute([$order_id, $pid, $qty, $product['price']]);
                }
                
                $_SESSION['cart'] = [];
                $_SESSION['success'] = "Order #$order_id placed successfully! Type: $order_type | Payment: $payment_method | Change: ₱" . number_format($change, 2);
            }
            header('Location: ' . $_SERVER['PHP_SELF']);
            exit;
    }
}

// Fetch products for POS
if (isset($_SESSION['user_id'])) {
    $stmt = $pdo->query("SELECT * FROM products ORDER BY category, name");
    $products = $stmt->fetchAll(PDO::FETCH_ASSOC);
    
    // Group products by category
    $categories = [];
    foreach ($products as $product) {
        $categories[$product['category']][] = $product;
    }
    
    // Get cart items with details
    $cart_items = [];
    $cart_total = 0;
    if (!empty($_SESSION['cart'])) {
        foreach ($_SESSION['cart'] as $pid => $qty) {
            $stmt = $pdo->prepare("SELECT * FROM products WHERE id = ?");
            $stmt->execute([$pid]);
            $product = $stmt->fetch(PDO::FETCH_ASSOC);
            if ($product) {
                $product['quantity'] = $qty;
                $product['subtotal'] = $product['price'] * $qty;
                $cart_items[] = $product;
                $cart_total += $product['subtotal'];
            }
        }
    }
}
?>

<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Marianne's Coffee Shop</title>
    <style>
        * {
            margin: 0;
            padding: 0;
            box-sizing: border-box;
        }
        
        body {
            font-family: 'Segoe UI', Tahoma, Geneva, Verdana, sans-serif;
            background: linear-gradient(135deg, #667eea 0%, #764ba2 100%);
            min-height: 100vh;
            padding: 20px;
        }
        
        /* Auth Styles */
        .auth-container {
            max-width: 450px;
            margin: 50px auto;
            background: white;
            padding: 40px;
            border-radius: 20px;
            box-shadow: 0 10px 30px rgba(0,0,0,0.2);
        }
        
        .auth-header {
            text-align: center;
            margin-bottom: 30px;
        }
        
        .auth-header h1 {
            color: #764ba2;
            font-size: 2.5em;
            margin-bottom: 10px;
        }
        
        .auth-header p {
            color: #666;
            font-size: 1.1em;
        }
        
        .auth-form {
            display: flex;
            flex-direction: column;
            gap: 20px;
        }
        
        .form-group {
            display: flex;
            flex-direction: column;
        }
        
        .form-group label {
            color: #333;
            font-weight: bold;
            margin-bottom: 8px;
        }
        
        .form-group input {
            padding: 15px;
            border: 2px solid #ddd;
            border-radius: 10px;
            font-size: 1em;
            transition: border 0.3s;
        }
        
        .form-group input:focus {
            outline: none;
            border-color: #764ba2;
        }
        
        .auth-btn {
            background: linear-gradient(135deg, #667eea 0%, #764ba2 100%);
            color: white;
            padding: 15px;
            border: none;
            border-radius: 10px;
            font-size: 1.2em;
            font-weight: bold;
            cursor: pointer;
            transition: transform 0.2s;
        }
        
        .auth-btn:hover {
            transform: translateY(-2px);
        }
        
        .auth-link {
            text-align: center;
            margin-top: 20px;
            color: #666;
        }
        
        .auth-link a {
            color: #764ba2;
            text-decoration: none;
            font-weight: bold;
        }
        
        .auth-link a:hover {
            text-decoration: underline;
        }
        
        .error-message {
            background: #dc3545;
            color: white;
            padding: 15px;
            border-radius: 10px;
            margin-bottom: 20px;
            text-align: center;
        }
        
        .success-message {
            background: #28a745;
            color: white;
            padding: 15px;
            border-radius: 10px;
            margin-bottom: 20px;
            text-align: center;
        }
        
        /* POS Styles */
        .container {
            max-width: 1400px;
            margin: 0 auto;
            display: grid;
            grid-template-columns: 2fr 1fr;
            gap: 20px;
        }
        
        .header {
            grid-column: 1 / -1;
            background: white;
            padding: 20px 30px;
            border-radius: 15px;
            box-shadow: 0 4px 6px rgba(0,0,0,0.1);
            display: flex;
            justify-content: space-between;
            align-items: center;
        }
        
        .header h1 {
            color: #764ba2;
            font-size: 2em;
        }
        
        .user-info {
            display: flex;
            align-items: center;
            gap: 20px;
        }
        
        .user-name {
            color: #666;
            font-weight: bold;
        }
        
        .logout-btn {
            background: #dc3545;
            color: white;
            padding: 10px 20px;
            border: none;
            border-radius: 8px;
            cursor: pointer;
            font-weight: bold;
            text-decoration: none;
        }
        
        .logout-btn:hover {
            background: #c82333;
        }
        
        .products-section {
            background: white;
            padding: 25px;
            border-radius: 15px;
            box-shadow: 0 4px 6px rgba(0,0,0,0.1);
            max-height: 80vh;
            overflow-y: auto;
        }
        
        .category {
            margin-bottom: 30px;
        }
        
        .category h2 {
            color: #764ba2;
            margin-bottom: 15px;
            padding-bottom: 10px;
            border-bottom: 2px solid #667eea;
        }
        
        .products-grid {
            display: grid;
            grid-template-columns: repeat(auto-fill, minmax(200px, 1fr));
            gap: 15px;
        }
        
        .product-card {
            background: linear-gradient(135deg, #667eea 0%, #764ba2 100%);
            padding: 20px;
            border-radius: 10px;
            color: white;
            cursor: pointer;
            transition: transform 0.2s;
        }
        
        .product-card:hover {
            transform: translateY(-5px);
        }
        
        .product-name {
            font-weight: bold;
            font-size: 1.1em;
            margin-bottom: 10px;
        }
        
        .product-price {
            font-size: 1.3em;
            color: #ffd700;
        }
        
        .cart-section {
            background: white;
            padding: 25px;
            border-radius: 15px;
            box-shadow: 0 4px 6px rgba(0,0,0,0.1);
            display: flex;
            flex-direction: column;
            max-height: 80vh;
        }
        
        .cart-section h2 {
            color: #764ba2;
            margin-bottom: 20px;
            padding-bottom: 10px;
            border-bottom: 2px solid #667eea;
        }
        
        .cart-items {
            flex: 1;
            overflow-y: auto;
            margin-bottom: 20px;
        }
        
        .cart-item {
            display: flex;
            justify-content: space-between;
            align-items: center;
            padding: 15px;
            background: #f8f9fa;
            border-radius: 8px;
            margin-bottom: 10px;
        }
        
        .cart-item-info {
            flex: 1;
        }
        
        .cart-item-name {
            font-weight: bold;
            color: #333;
        }
        
        .cart-item-details {
            color: #666;
            font-size: 0.9em;
        }
        
        .remove-btn {
            background: #dc3545;
            color: white;
            border: none;
            padding: 8px 15px;
            border-radius: 5px;
            cursor: pointer;
            text-decoration: none;
        }
        
        .remove-btn:hover {
            background: #c82333;
        }
        
        .cart-total {
            background: linear-gradient(135deg, #667eea 0%, #764ba2 100%);
            color: white;
            padding: 20px;
            border-radius: 10px;
            margin-bottom: 15px;
        }
        
        .cart-total h3 {
            font-size: 1.5em;
        }
        
        .checkout-form input, .checkout-form select {
            width: 100%;
            padding: 12px;
            border: 2px solid #ddd;
            border-radius: 8px;
            margin-bottom: 10px;
            font-size: 1em;
        }
        
        .checkout-form select {
            background: white;
            cursor: pointer;
        }
        
        .order-type-buttons {
            display: grid;
            grid-template-columns: 1fr 1fr;
            gap: 10px;
            margin-bottom: 10px;
        }
        
        .order-type-btn {
            padding: 15px;
            border: 2px solid #ddd;
            border-radius: 8px;
            background: white;
            cursor: pointer;
            font-weight: bold;
            font-size: 1em;
            transition: all 0.3s;
            display: flex;
            flex-direction: column;
            align-items: center;
            gap: 5px;
        }
        
        .order-type-btn:hover {
            border-color: #764ba2;
            background: #f8f9fa;
        }
        
        .order-type-btn.active {
            background: linear-gradient(135deg, #667eea 0%, #764ba2 100%);
            color: white;
            border-color: #764ba2;
        }
        
        .order-type-btn .icon {
            font-size: 1.5em;
        }
        
        .change-display {
            background: #28a745;
            color: white;
            padding: 10px;
            border-radius: 5px;
            text-align: center;
            font-weight: bold;
            margin-top: 5px;
        }
        
        .checkout-btn, .clear-btn {
            width: 100%;
            padding: 15px;
            border: none;
            border-radius: 8px;
            font-size: 1.1em;
            font-weight: bold;
            cursor: pointer;
            margin-bottom: 10px;
            text-decoration: none;
            display: block;
            text-align: center;
        }
        
        .checkout-btn {
            background: #28a745;
            color: white;
        }
        
        .checkout-btn:hover {
            background: #218838;
        }
        
        .clear-btn {
            background: #dc3545;
            color: white;
        }
        
        .clear-btn:hover {
            background: #c82333;
        }
        
        .empty-cart {
            text-align: center;
            color: #999;
            padding: 40px;
        }
        
        .add-form {
            display: flex;
            gap: 10px;
            margin-top: 10px;
        }
        
        .add-form input {
            width: 60px;
            padding: 5px;
            border: 1px solid white;
            border-radius: 5px;
        }
        
        .add-form button {
            flex: 1;
            background: white;
            color: #764ba2;
            border: none;
            padding: 8px;
            border-radius: 5px;
            cursor: pointer;
            font-weight: bold;
        }
        
        .add-form button:hover {
            background: #f0f0f0;
        }
    </style>
</head>
<body>
    <?php if ($page === 'login'): ?>
        <!-- Login Page -->
        <div class="auth-container">
            <div class="auth-header">
                <h1>☕ Marianne's</h1>
                <p>Coffee Shop POS System</p>
            </div>
            
            <?php if (isset($_SESSION['error'])): ?>
                <div class="error-message"><?= htmlspecialchars($_SESSION['error']) ?></div>
                <?php unset($_SESSION['error']); ?>
            <?php endif; ?>
            
            <?php if (isset($_SESSION['success'])): ?>
                <div class="success-message"><?= htmlspecialchars($_SESSION['success']) ?></div>
                <?php unset($_SESSION['success']); ?>
            <?php endif; ?>
            
            <form method="POST" action="?action=login" class="auth-form">
                <div class="form-group">
                    <label>Username</label>
                    <input type="text" name="username" required autocomplete="username">
                </div>
                <div class="form-group">
                    <label>Password</label>
                    <input type="password" name="password" required autocomplete="current-password">
                </div>
                <button type="submit" class="auth-btn">Login</button>
            </form>
            
            <div class="auth-link">
                Don't have an account? <a href="?page=register">Register here</a>
            </div>
        </div>
        
    <?php elseif ($page === 'register'): ?>
        <!-- Register Page -->
        <div class="auth-container">
            <div class="auth-header">
                <h1>☕ Register</h1>
                <p>Create your account</p>
            </div>
            
            <?php if (isset($_SESSION['error'])): ?>
                <div class="error-message"><?= htmlspecialchars($_SESSION['error']) ?></div>
                <?php unset($_SESSION['error']); ?>
            <?php endif; ?>
            
            <form method="POST" action="?action=register" class="auth-form">
                <div class="form-group">
                    <label>Full Name</label>
                    <input type="text" name="full_name" required autocomplete="name">
                </div>
                <div class="form-group">
                    <label>Username</label>
                    <input type="text" name="username" required autocomplete="username">
                </div>
                <div class="form-group">
                    <label>Password</label>
                    <input type="password" name="password" required autocomplete="new-password">
                </div>
                <div class="form-group">
                    <label>Confirm Password</label>
                    <input type="password" name="confirm_password" required autocomplete="new-password">
                </div>
                <button type="submit" class="auth-btn">Register</button>
            </form>
            
            <div class="auth-link">
                Already have an account? <a href="?page=login">Login here</a>
            </div>
        </div>
        
    <?php else: ?>
        <!-- POS System -->
        <div class="container">
            <div class="header">
                <h1>☕Coffee Shop</h1>
                <div class="user-info">
                    <span class="user-name">👤 <?= htmlspecialchars($_SESSION['full_name']) ?></span>
                    <a href="?action=logout" class="logout-btn">Logout</a>
                </div>
            </div>
            
            <?php if (isset($_SESSION['success'])): ?>
            <div class="success-message" style="grid-column: 1 / -1;">
                <?= htmlspecialchars($_SESSION['success']) ?>
            </div>
            <?php unset($_SESSION['success']); endif; ?>
            
            <div class="products-section">
                <h2>Menu</h2>
                <?php foreach ($categories as $category => $items): ?>
                <div class="category">
                    <h2><?= htmlspecialchars($category) ?></h2>
                    <div class="products-grid">
                        <?php foreach ($items as $product): ?>
                        <div class="product-card">
                            <div class="product-name"><?= htmlspecialchars($product['name']) ?></div>
                            <div class="product-price">₱<?= number_format($product['price'], 2) ?></div>
                            <form method="POST" action="?action=add_to_cart" class="add-form">
                                <input type="hidden" name="product_id" value="<?= $product['id'] ?>">
                                <input type="number" name="quantity" value="1" min="1" max="99">
                                <button type="submit">Add to Cart</button>
                            </form>
                        </div>
                        <?php endforeach; ?>
                    </div>
                </div>
                <?php endforeach; ?>
            </div>
            
            <div class="cart-section">
                <h2>Current Order</h2>
                
                <?php if (empty($cart_items)): ?>
                    <div class="empty-cart">
                        <p>🛒 Cart is empty</p>
                    </div>
                <?php else: ?>
                    <div class="cart-items">
                        <?php foreach ($cart_items as $item): ?>
                        <div class="cart-item">
                            <div class="cart-item-info">
                                <div class="cart-item-name"><?= htmlspecialchars($item['name']) ?></div>
                                <div class="cart-item-details">
                                    <?= $item['quantity'] ?> x ₱<?= number_format($item['price'], 2) ?> 
                                    = ₱<?= number_format($item['subtotal'], 2) ?>
                                </div>
                            </div>
                            <a href="?action=remove_from_cart&id=<?= $item['id'] ?>" class="remove-btn">Remove</a>
                        </div>
                        <?php endforeach; ?>
                    </div>
                    
                    <div class="cart-total">
                        <h3>Total: ₱<?= number_format($cart_total, 2) ?></h3>
                    </div>
                    
                    <form method="POST" action="?action=checkout" class="checkout-form" id="checkoutForm">
                        <input type="text" name="customer_name" placeholder="Customer Name (optional)" autocomplete="off">
                        
                        <div class="order-type-buttons">
                            <div class="order-type-btn active" data-type="Dine-in">
                                <span class="icon">🍽️</span>
                                <span>Dine-in</span>
                            </div>
                            <div class="order-type-btn" data-type="Take-out">
                                <span class="icon">🥡</span>
                                <span>Take-out</span>
                            </div>
                        </div>
                        <input type="hidden" name="order_type" id="orderType" value="Dine-in">
                        
                        <select name="payment_method" id="paymentMethod" required>
                            <option value="">Select Payment Method</option>
                            <option value="Cash">💵 Cash</option>
                            <option value="Credit Card">💳 Credit Card</option>
                            <option value="Debit Card">💳 Debit Card</option>
                            <option value="GCash">📱 GCash</option>
                            <option value="PayMaya">📱 PayMaya</option>
                        </select>
                        
                        <div id="cashPayment" style="display: none;">
                            <input type="number" name="amount_paid" id="amountPaid" placeholder="Amount Paid" step="0.01" min="0">
                            <div id="changeDisplay" class="change-display" style="display: none;">
                                Change: ₱<span id="changeAmount">0.00</span>
                            </div>
                        </div>
                        
                        <button type="submit" class="checkout-btn">Complete Order</button>
                    </form>
                    
                    <script>
                        // Order type selection
                        const orderTypeButtons = document.querySelectorAll('.order-type-btn');
                        const orderTypeInput = document.getElementById('orderType');
                        
                        orderTypeButtons.forEach(btn => {
                            btn.addEventListener('click', function() {
                                orderTypeButtons.forEach(b => b.classList.remove('active'));
                                this.classList.add('active');
                                orderTypeInput.value = this.dataset.type;
                            });
                        });
                        
                        // Payment method handling
                        const paymentMethod = document.getElementById('paymentMethod');
                        const cashPayment = document.getElementById('cashPayment');
                        const amountPaid = document.getElementById('amountPaid');
                        const changeDisplay = document.getElementById('changeDisplay');
                        const changeAmount = document.getElementById('changeAmount');
                        const totalAmount = <?= $cart_total ?>;
                        
                        paymentMethod.addEventListener('change', function() {
                            if (this.value === 'Cash') {
                                cashPayment.style.display = 'block';
                                amountPaid.required = true;
                            } else {
                                cashPayment.style.display = 'none';
                                amountPaid.required = false;
                                amountPaid.value = totalAmount;
                            }
                        });
                        
                        amountPaid.addEventListener('input', function() {
                            const paid = parseFloat(this.value) || 0;
                            const change = paid - totalAmount;
                            
                            if (paid >= totalAmount) {
                                changeDisplay.style.display = 'block';
                                changeAmount.textContent = change.toFixed(2);
                                changeDisplay.style.background = '#28a745';
                            } else if (paid > 0) {
                                changeDisplay.style.display = 'block';
                                changeAmount.textContent = 'Insufficient';
                                changeDisplay.style.background = '#dc3545';
                            } else {
                                changeDisplay.style.display = 'none';
                            }
                        });
                        
                        document.getElementById('checkoutForm').addEventListener('submit', function(e) {
                            const method = paymentMethod.value;
                            if (!method) {
                                e.preventDefault();
                                alert('Please select a payment method');
                                return false;
                            }
                            
                            if (method === 'Cash') {
                                const paid = parseFloat(amountPaid.value) || 0;
                                if (paid < totalAmount) {
                                    e.preventDefault();
                                    alert('Insufficient payment amount!');
                                    return false;
                                }
                            } else {
                                amountPaid.value = totalAmount;
                            }
                        });
                    </script>
                    
                    <a href="?action=clear_cart" class="clear-btn" onclick="return confirm('Clear cart?')">Clear Cart</a>
                <?php endif; ?>
            </div>
        </div>
    <?php endif; ?>
</body>
</html>