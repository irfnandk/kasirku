<?php
// Cegah warning/notice PHP merusak format JSON
error_reporting(0);
ini_set('display_errors', 0);

header('Content-Type: application/json; charset=utf-8');
header('Access-Control-Allow-Origin: *');
header('Access-Control-Allow-Methods: GET, POST, OPTIONS');
header('Access-Control-Allow-Headers: Content-Type');

if ($_SERVER['REQUEST_METHOD'] === 'OPTIONS') {
    http_response_code(200);
    exit;
}

// =========================================================================
// 1. KONFIGURASI DATABASE (WAJIB SESUAIKAN DENGAN HOSTING / XAMPP ANDA)
// =========================================================================
$host = 'localhost';
$db   = 'ia_printing_db'; // Ganti dengan nama DB di cPanel/phpMyAdmin
$user = 'root';           // Ganti dengan user DB hosting
$pass = '';               // Ganti dengan password DB hosting

try {
    $pdo = new PDO("mysql:host=$host;dbname=$db;charset=utf8mb4", $user, $pass, [
        PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
        PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
        PDO::ATTR_EMULATE_PREPARES => false
    ]);
} catch (Throwable $e) {
    http_response_code(500);
    echo json_encode([
        'error' => 'Koneksi database gagal',
        'detail' => $e->getMessage()
    ]);
    exit;
}

$action = $_GET['action'] ?? '';

// =========================================================================
// 2. ENDPOINT LOAD DATA
// =========================================================================
if ($action === 'load') {
    try {
        $settingsRow = $pdo->query("SELECT * FROM settings WHERE id = 1")->fetch();
        $settings = [
            'storeName'    => $settingsRow['store_name'] ?? 'IA Printing',
            'tagline'      => $settingsRow['tagline'] ?? '',
            'address'      => $settingsRow['address'] ?? '',
            'phoneDisplay' => $settingsRow['phone_display'] ?? '',
            'logoSrc'      => $settingsRow['logo_src'] ?? '241067.webp',
            'footerNote'   => $settingsRow['footer_note'] ?? ''
        ];

        $staffAccounts = $pdo->query("SELECT id, name, role, label, password FROM staff_accounts ORDER BY role DESC, name ASC")->fetchAll();

        $stocks = array_map(function ($r) {
            return [
                'id'          => $r['id'],
                'name'        => $r['name'],
                'size'        => $r['size'],
                'unit'        => $r['unit'],
                'qty'         => (int)$r['qty'],
                'minAlert'    => (int)$r['min_alert'],
                'costPerUnit' => (int)$r['cost_per_unit']
            ];
        }, $pdo->query("SELECT * FROM stocks")->fetchAll());

        $services = array_map(function ($r) {
            return [
                'id'           => $r['id'],
                'name'         => $r['name'],
                'category'     => $r['category'],
                'paperSize'    => $r['paper_size'],
                'stockId'      => $r['stock_id'] ?? '',
                'unit'         => $r['unit'],
                'price'        => (int)$r['price'],
                'tier100Price' => (int)$r['tier_100_price'],
                'tier500Price' => (int)$r['tier_500_price'],
                'cost'         => (int)$r['cost']
            ];
        }, $pdo->query("SELECT * FROM services")->fetchAll());

        $txRows = $pdo->query("SELECT * FROM transactions ORDER BY created_at DESC")->fetchAll();
        $itemStmt = $pdo->prepare("SELECT * FROM transaction_items WHERE transaction_id = ?");
        $transactions = [];

        foreach ($txRows as $t) {
            $itemStmt->execute([$t['id']]);
            $items = array_map(function ($i) {
                return [
                    'serviceId' => $i['service_id'] ?? '',
                    'name'      => $i['name'],
                    'note'      => $i['note'] ?? '',
                    'paperSize' => $i['paper_size'],
                    'stockId'   => $i['stock_id'] ?? '',
                    'qty'       => (int)$i['qty'],
                    'unit'      => $i['unit'],
                    'unitPrice' => (int)$i['unit_price'],
                    'cost'      => (int)$i['cost']
                ];
            }, $itemStmt->fetchAll());

            $transactions[] = [
                'id'             => $t['id'],
                'invoiceNo'      => $t['invoice_no'],
                'date'           => $t['date'],
                'createdAt'      => date('c', strtotime($t['created_at'])),
                'customerName'   => $t['customer_name'],
                'customerPhone'  => $t['customer_phone'] ?? '',
                'items'          => $items,
                'subtotal'       => (int)$t['subtotal'],
                'discountType'   => $t['discount_type'],
                'discountValue'  => (int)$t['discount_value'],
                'discountAmount' => (int)$t['discount_amount'],
                'total'          => (int)$t['total'],
                'paidAmount'     => (int)$t['paid_amount'],
                'cashReceived'   => (int)$t['cash_received'],
                'changeAmount'   => (int)$t['change_amount'],
                'paymentMethod'  => $t['payment_method'],
                'paymentStatus'  => $t['payment_status'],
                'orderStatus'    => $t['order_status'],
                'cashierId'      => $t['cashier_id'] ?? '',
                'cashierName'    => $t['cashier_name'] ?? '',
                'cashierLabel'   => $t['cashier_label'] ?? '',
                'cashierFull'    => $t['cashier_full'] ?? '',
                'settledBy'      => $t['settled_by'] ?? ''
            ];
        }

        $expenses = array_map(function ($e) {
            return [
                'id'       => $e['id'],
                'date'     => $e['date'],
                'category' => $e['category'],
                'title'    => $e['title'],
                'amount'   => (int)$e['amount']
            ];
        }, $pdo->query("SELECT * FROM expenses ORDER BY date DESC, created_at DESC")->fetchAll());

        echo json_encode([
            'settings'      => $settings,
            'staffAccounts' => $staffAccounts,
            'stocks'        => $stocks,
            'services'      => $services,
            'transactions'  => $transactions,
            'expenses'      => $expenses
        ]);
    } catch (Throwable $e) {
        http_response_code(500);
        echo json_encode(['error' => 'Gagal membaca tabel: ' . $e->getMessage()]);
    }
    exit;
}

// =========================================================================
// 3. ENDPOINT SYNC DATA
// =========================================================================
if ($action === 'sync' && $_SERVER['REQUEST_METHOD'] === 'POST') {
    $data = json_decode(file_get_contents('php://input'), true);
    if (!$data || !isset($data['settings'])) {
        http_response_code(400);
        echo json_encode(['error' => 'Payload JSON tidak valid']);
        exit;
    }

    try {
        $pdo->beginTransaction();

        // Update Settings
        $s = $data['settings'];
        $pdo->prepare("UPDATE settings SET store_name=?, tagline=?, address=?, phone_display=?, logo_src=?, footer_note=? WHERE id=1")
            ->execute([
                $s['storeName'] ?? 'IA Printing',
                $s['tagline'] ?? '',
                $s['address'] ?? '',
                $s['phoneDisplay'] ?? '',
                $s['logoSrc'] ?? '241067.webp',
                $s['footerNote'] ?? ''
            ]);

        // Replace Staff
        if (isset($data['staffAccounts']) && is_array($data['staffAccounts'])) {
            $pdo->exec("DELETE FROM staff_accounts");
            $stfStmt = $pdo->prepare("INSERT INTO staff_accounts (id, name, role, label, password) VALUES (?,?,?,?,?)");
            foreach ($data['staffAccounts'] as $a) {
                $stfStmt->execute([$a['id'], $a['name'], $a['role'], $a['label'], $a['password']]);
            }
        }

        // Upsert Stocks
        if (isset($data['stocks']) && is_array($data['stocks'])) {
            $stkStmt = $pdo->prepare("INSERT INTO stocks (id, name, size, unit, qty, min_alert, cost_per_unit) VALUES (?,?,?,?,?,?,?)
                ON DUPLICATE KEY UPDATE name=VALUES(name), size=VALUES(size), unit=VALUES(unit), qty=VALUES(qty), min_alert=VALUES(min_alert), cost_per_unit=VALUES(cost_per_unit)");
            foreach ($data['stocks'] as $st) {
                $stkStmt->execute([$st['id'], $st['name'], $st['size'], $st['unit'], (int)$st['qty'], (int)$st['minAlert'], (int)$st['costPerUnit']]);
            }
        }

        // Upsert Services
        if (isset($data['services']) && is_array($data['services'])) {
            $srvStmt = $pdo->prepare("INSERT INTO services (id, name, category, paper_size, stock_id, unit, price, tier_100_price, tier_500_price, cost) VALUES (?,?,?,?,?,?,?,?,?,?)
                ON DUPLICATE KEY UPDATE name=VALUES(name), category=VALUES(category), paper_size=VALUES(paper_size), stock_id=VALUES(stock_id), unit=VALUES(unit), price=VALUES(price), tier_100_price=VALUES(tier_100_price), tier_500_price=VALUES(tier_500_price), cost=VALUES(cost)");
            foreach ($data['services'] as $sv) {
                $stockId = !empty($sv['stockId']) ? $sv['stockId'] : null;
                $srvStmt->execute([$sv['id'], $sv['name'], $sv['category'], $sv['paperSize'], $stockId, $sv['unit'], (int)$sv['price'], (int)$sv['tier100Price'], (int)$sv['tier500Price'], (int)$sv['cost']]);
            }
        }

        // Replace Transactions & Items
        if (isset($data['transactions']) && is_array($data['transactions'])) {
            $pdo->exec("DELETE FROM transaction_items");
            $pdo->exec("DELETE FROM transactions");
            $txStmt = $pdo->prepare("INSERT INTO transactions (id, invoice_no, date, created_at, customer_name, customer_phone, subtotal, discount_type, discount_value, discount_amount, total, paid_amount, cash_received, change_amount, payment_method, payment_status, order_status, cashier_id, cashier_name, cashier_label, cashier_full, settled_by)
                VALUES (?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?)");
            $itStmt = $pdo->prepare("INSERT INTO transaction_items (transaction_id, service_id, name, note, paper_size, stock_id, qty, unit, unit_price, cost) VALUES (?,?,?,?,?,?,?,?,?,?)");

            foreach ($data['transactions'] as $t) {
                $ts = !empty($t['createdAt']) ? strtotime($t['createdAt']) : time();
                $createdAt = date('Y-m-d H:i:s', $ts);
                $txStmt->execute([
                    $t['id'], $t['invoiceNo'], $t['date'] ?? date('Y-m-d'), $createdAt,
                    $t['customerName'] ?? 'Pelanggan Umum', $t['customerPhone'] ?? '',
                    (int)$t['subtotal'], $t['discountType'] ?? 'rp', (int)$t['discountValue'], (int)$t['discountAmount'],
                    (int)$t['total'], (int)$t['paidAmount'], (int)$t['cashReceived'], (int)$t['changeAmount'],
                    $t['paymentMethod'] ?? 'Tunai', $t['paymentStatus'] ?? 'Lunas', $t['orderStatus'] ?? 'Selesai',
                    $t['cashierId'] ?? '', $t['cashierName'] ?? '', $t['cashierLabel'] ?? '', $t['cashierFull'] ?? '',
                    !empty($t['settledBy']) ? $t['settledBy'] : null
                ]);
                foreach ($t['items'] ?? [] as $i) {
                    $itStmt->execute([
                        $t['id'],
                        !empty($i['serviceId']) ? $i['serviceId'] : null,
                        $i['name'],
                        $i['note'] ?? '',
                        $i['paperSize'] ?? 'A4',
                        !empty($i['stockId']) ? $i['stockId'] : null,
                        (int)$i['qty'],
                        $i['unit'] ?? 'lbr',
                        (int)$i['unitPrice'],
                        (int)$i['cost']
                    ]);
                }
            }
        }

        // Replace Expenses
        if (isset($data['expenses']) && is_array($data['expenses'])) {
            $pdo->exec("DELETE FROM expenses");
            $expStmt = $pdo->prepare("INSERT INTO expenses (id, date, category, title, amount) VALUES (?,?,?,?,?)");
            foreach ($data['expenses'] as $e) {
                $expStmt->execute([$e['id'], $e['date'] ?? date('Y-m-d'), $e['category'], $e['title'], (int)$e['amount']]);
            }
        }

        $pdo->commit();
        echo json_encode(['status' => 'ok']);
    } catch (Throwable $e) {
        if ($pdo->inTransaction()) $pdo->rollBack();
        http_response_code(500);
        echo json_encode(['error' => 'Gagal sync DB: ' . $e->getMessage()]);
    }
    exit;
}

echo json_encode(['error' => 'Aksi tidak dikenal']);