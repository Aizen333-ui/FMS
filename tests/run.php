<?php
declare(strict_types=1);

use Fms\Auth;
use Fms\Catalog;
use Fms\Database;
use Fms\Http;
use Fms\Router;
use Fms\Schema;
use Fms\Services\AdminService;
use Fms\Services\BackupService;
use Fms\Services\CustomerService;
use Fms\Services\MaterialService;
use Fms\Services\PaymentService;
use Fms\Services\ProductService;
use Fms\Services\ProductionService;
use Fms\Services\ReportService;
use Fms\Services\ReturnService;
use Fms\Services\SalesService;
use Fms\Services\UserService;
use Fms\Services\WorkerService;
use Fms\ValidationException;

$database = sys_get_temp_dir() . '/fms-test-' . getmypid() . '.sqlite';
@unlink($database);
putenv('FMS_TESTING=1');
putenv('FMS_CONNECTION_STRING=sqlite:' . $database);
require dirname(__DIR__) . '/src/bootstrap.php';
require dirname(__DIR__) . '/src/routes.php';

$passed = 0;
$failed = 0;
ob_start();

function check(bool $condition, string $message): void
{
    global $passed, $failed;
    if ($condition) {
        $passed++;
        echo "PASS {$message}\n";
        return;
    }
    $failed++;
    echo "FAIL {$message}\n";
}

function expect(callable $action, string $fragment, string $message): void
{
    try {
        $action();
        check(false, $message . ' (no exception)');
    } catch (ValidationException $e) {
        check(str_contains($e->getMessage(), $fragment), $message . ' [' . $e->getMessage() . ']');
    }
}

$config = require dirname(__DIR__) . '/config/database.php';
check($config['connection_string'] === '', 'committed connection string stays empty');

Schema::apply(Database::pdo());
check(Database::driver() === 'sqlite', 'test database is sqlite');
$legacyProducts = new \PDO('sqlite::memory:');
$legacyProducts->exec('CREATE TABLE Products (ProductID INTEGER PRIMARY KEY, Name TEXT NOT NULL, Unit TEXT NOT NULL)');
$legacyProducts->exec("INSERT INTO Products (Name, Unit) VALUES ('Legacy Product', 'Piece')");
Schema::ensureProductUnitPrice($legacyProducts);
check(
    $legacyProducts->query('SELECT UnitPrice FROM Products')->fetchColumn() === null,
    'product price migration leaves existing products unpriced'
);
$legacySales = new \PDO('sqlite::memory:');
$legacySales->exec('CREATE TABLE Sales (SaleID INTEGER PRIMARY KEY, PaymentStatus TEXT NOT NULL)');
$legacySales->exec('CREATE TABLE SalesPayment (SalesPaymentID INTEGER PRIMARY KEY, SaleID INTEGER, AmountPaid REAL)');
$legacySales->exec("INSERT INTO Sales (SaleID, PaymentStatus) VALUES (1, 'Paid'), (2, 'Pending'), (3, 'Partial')");
$legacySales->exec('INSERT INTO SalesPayment (SaleID, AmountPaid) VALUES (1, 100), (2, 100), (3, 100)');
Schema::ensureSalesPaymentReconciliation($legacySales);
check(
    (int) $legacySales->query('SELECT PaymentReconciliationRequired FROM Sales WHERE SaleID = 3')->fetchColumn() === 1
        && (int) $legacySales->query('SELECT COUNT(*) FROM SalesPayment WHERE SaleID = 2')->fetchColumn() === 0,
    'legacy partial sales are flagged for reconciliation and false pending receipts are removed'
);
Database::execute(
    'INSERT INTO RawMaterial (Name, Quantity, Unit, UnitPrice) VALUES (?, ?, ?, ?)',
    ['Legacy Lime', 4, 'Pail', 8]
);
Database::execute('DROP TABLE MaterialCatalog');
Schema::ensureMaterialCatalog(Database::pdo());
check(
    in_array(['Name' => 'Legacy Lime', 'Unit' => 'Pail'], MaterialService::materials(), true),
    'runtime migration creates a missing catalog and imports existing stock names and units'
);

expect(fn () => Auth::attemptStaff('', ''), 'Please enter username and password', 'blank staff login');
expect(fn () => AdminService::createFirst('root', 'secret', 'other'), 'do not match', 'admin password confirmation');
AdminService::createFirst('root', 'secret', 'secret');
check(AdminService::count() === 1, 'first administrator is created');
expect(fn () => AdminService::delete(1), 'last admin', 'last administrator cannot be deleted');
AdminService::add('backup-admin', 'secret', 'secret');
$second = (int) Database::value('SELECT AdminID FROM SystemAdmins WHERE Username = ?', ['backup-admin']);
AdminService::delete($second);
check(AdminService::count() === 1, 'extra administrator can be deleted');

Auth::attemptAdmin('root', 'secret');
check(Auth::role() === 'Administrator', 'administrator login');
UserService::add('Owner One', 'owner', 'owner-pass', 'Owner');
UserService::add('Factory Lead', 'manager', 'manager-pass', 'Manager');
UserService::add('Sales One', 'seller', 'seller-pass', 'Sales Person');
UserService::add('Old Account', 'legacy', 'legacy-pass', 'Sales Person');
Database::execute('UPDATE Users SET Password = ?, PasswordHash = NULL WHERE Username = ?', ['plain-pass', 'legacy']);
Auth::logout();
Auth::attemptStaff('legacy', 'plain-pass');
check(Auth::role() === 'Sales Person', 'legacy plaintext password still signs in');
Auth::logout();
Auth::attemptStaff('owner', 'owner-pass');
check(Auth::home() === '/owner', 'owner home route');
$seller = (int) Database::value('SELECT UserID FROM Users WHERE Username = ?', ['seller']);
UserService::toggle($seller);
Auth::logout();
expect(fn () => Auth::attemptStaff('seller', 'seller-pass'), 'disabled', 'disabled account cannot sign in');
UserService::toggle($seller);
Auth::attemptStaff('seller', 'seller-pass');

expect(fn () => CustomerService::add('  ', '', ''), 'customer name', 'customer name is required');
CustomerService::add('Amina Khan', '03001234567', 'Lahore');
$id = (int) Database::value('SELECT CustomerID FROM Customers WHERE CustomerName = ?', ['Amina Khan']);
expect(fn () => CustomerService::update($id, 'Amina Khan', '03001234567', 'Lahore'), 'No changes', 'unchanged customer is rejected');
CustomerService::update($id, 'Amina Khan', '03007654321', 'Lahore');
check(count(CustomerService::list('030076')) === 1, 'customer search finds the new phone');

expect(fn () => WorkerService::add('Al', 'Labor', '100'), 'alphabets', 'short worker name is rejected');
expect(fn () => WorkerService::add('Ali1', 'Labor', '100'), 'alphabets', 'worker name cannot contain digits');
expect(fn () => WorkerService::add('Ali Raza', '', '25000'), 'role is required', 'worker role is required');
expect(fn () => WorkerService::add('Ali Raza', str_repeat('R', 51), '25000'), '50 characters', 'worker role length is limited');
WorkerService::add('Ali Raza', 'Electrical Technician', '25000');
$worker = Database::one('SELECT WorkerID FROM Workers WHERE Name = ?', ['Ali Raza']);
$workerId = (int) $worker['WorkerID'];
check(WorkerService::countsByRole()['Electrical Technician'] === 1, 'custom worker role count');
expect(fn () => WorkerService::update(0, 'Ali Raza', 'Electrical Technician', '25000'), 'Select a worker', 'worker update requires a selected worker');
expect(fn () => WorkerService::update($workerId, 'Ali Raza', 'Electrical Technician', '25000'), 'No changes', 'unchanged worker is rejected');
WorkerService::update($workerId, 'Ali Raza', 'Senior Electrical Technician', '27500');
check(WorkerService::countsByRole()['Senior Electrical Technician'] === 1, 'worker role and salary can be updated');

check(ProductService::list() === [], 'products start empty, like workers');
expect(fn () => ProductionService::record('Tuff Tile', '1', date('Y-m-d')), 'select a product', 'production requires a product the owner added');
ProductService::add('Tuff Tile', 'Sqft', '20');
ProductService::add('Solid Block', 'Piece', '35');
ProductService::add('Hollow Block', 'Piece', '40');
expect(fn () => ProductService::add('Invalid Price Product', 'Piece', '-1'), 'unit price', 'product unit price cannot be negative');
Database::execute(
    'INSERT INTO Products (Name, Unit, UnitPrice) VALUES (?, ?, ?)',
    ['Legacy Unpriced Product', 'Piece', null]
);
$unpricedId = (int) Database::pdo()->lastInsertId();
expect(
    fn () => SalesService::addToCart($id, 'Legacy Unpriced Product', '1', '5'),
    'unit price',
    'an unpriced legacy product cannot be added to a sale'
);
ProductService::updatePrice($unpricedId, '5.25');
check(
    abs((float) ProductService::find('Legacy Unpriced Product')['UnitPrice'] - 5.25) < 0.001,
    'owner can set a price on an existing unpriced product'
);
expect(fn () => ProductService::remove(0), 'Select a product', 'product removal requires a selected product');
expect(fn () => ProductionService::record('Tuff Tile', '10001', date('Y-m-d')), '10000', 'production above 10000 is rejected');
expect(fn () => ProductionService::record('Tuff Tile', '0', date('Y-m-d')), '10000', 'zero production is rejected');
expect(fn () => ProductionService::record('Tuff Tile', '5', '2999-01-01'), 'Future', 'future production date is rejected');
ProductionService::record('Tuff Tile', '4', date('Y-m-d'));
ProductionService::record('Tuff Tile', '3', date('Y-m-d'));
$stockRows = SalesService::availableProducts();
$tuffStock = array_values(array_filter(
    $stockRows,
    static fn (array $row): bool => $row['ProductName'] === 'Tuff Tile'
))[0] ?? null;
check(
    $tuffStock !== null && abs((float) $tuffStock['UnitPrice'] - 20.0) < 0.001,
    'available stock includes the saved product unit price'
);
ProductionService::record('Solid Block', '500', date('Y-m-d'));
ProductionService::record('Hollow Block', '501', date('Y-m-d'));
$tuffTile = ProductService::find('Tuff Tile');
expect(fn () => ProductService::remove((int) $tuffTile['ProductID']), 'production records', 'product with production history cannot be removed');
ProductService::add('Temporary Product', 'Unit', '0');
$temporaryProduct = ProductService::find('Temporary Product');
ProductService::remove((int) $temporaryProduct['ProductID']);
check(ProductService::find('Temporary Product') === null, 'unused product can be removed');
$dash = SalesService::dashboard();
check($dash['low_stock'] === 3, 'dashboard low stock uses 500');
$low = ProductionService::search('', 'Low Stock');
check(count($low) === 4, 'product low stock uses 5000 and excludes zero');

MaterialService::add('Cement', 'Bag', '10', '50');
MaterialService::add('Cement', 'Bag', '10', '60');
$payments = PaymentService::list();
check(count($payments) === 2, 'material receipt creates an expense');
check(abs((float) $payments[1]['Amount'] - 500.0) < 0.001 || abs((float) $payments[0]['Amount'] - 500.0) < 0.001, 'expense equals quantity times price');
MaterialService::remove(null, 'Cement', '10');
$cement = MaterialService::list();
check(count($cement) === 1 && abs((float) $cement[0]['Quantity'] - 10) < 0.001, 'named removal changes only the oldest line');
MaterialService::recordUsage(null, 'Cement', '6', date('Y-m-d'));
$left = (float) Database::value('SELECT Quantity FROM RawMaterial WHERE Name = ?', ['Cement']);
check(abs($left - 4) < 0.001, 'usage spreads across stock lines');
expect(fn () => MaterialService::recordUsage(null, 'Cement', '100', date('Y-m-d')), 'Not enough', 'usage cannot exceed stock');
MaterialService::add('Recycled Aggregate', 'Cubic Yard', '3', '12');
check(
    in_array(['Name' => 'Recycled Aggregate', 'Unit' => 'Cubic Yard'], MaterialService::materials(), true),
    'custom material and unit are saved in the material catalog'
);
expect(
    fn () => MaterialService::add('Recycled Aggregate', 'Ton', '1', '12'),
    'already exists with unit',
    'an existing material cannot be added with a conflicting unit'
);
MaterialService::recordUsage(null, 'Recycled Aggregate', '1', date('Y-m-d'));
check(
    abs((float) Database::value('SELECT Quantity FROM RawMaterial WHERE Name = ?', ['Recycled Aggregate']) - 2) < 0.001,
    'custom catalog materials can be used in factory usage'
);
PaymentService::add('Recycled Aggregate', '', '10', date('Y-m-d'));
$materialPayment = Database::one(
    "SELECT PaymentID, Amount FROM Payments WHERE Reason = 'Recycled Aggregate' ORDER BY PaymentID DESC LIMIT 1"
);
PaymentService::adjust((int) $materialPayment['PaymentID'], 'Recycled Aggregate', '4');
check(
    abs((float) Database::value('SELECT Amount FROM Payments WHERE PaymentID = ?', [(int) $materialPayment['PaymentID']]) - 6) < 0.001,
    'custom material payment reasons can be adjusted'
);

PaymentService::add('Factory Rent', '', '100', date('Y-m-d'));
$rent = Database::one("SELECT PaymentID FROM Payments WHERE Reason = 'Factory Rent'");
expect(fn () => PaymentService::adjust((int) $rent['PaymentID'], 'Diesel Expense', ''), 'does not match', 'payment reason must match');
PaymentService::adjust((int) $rent['PaymentID'], 'Factory Rent', '40');
$remaining = (float) Database::value('SELECT Amount FROM Payments WHERE PaymentID = ?', [(int) $rent['PaymentID']]);
check(abs($remaining - 60) < 0.001, 'partial payment reduction');
PaymentService::adjust((int) $rent['PaymentID'], '', '60');
check(Database::one('SELECT PaymentID FROM Payments WHERE PaymentID = ?', [(int) $rent['PaymentID']]) === null, 'removing the full remainder deletes the payment');

$totals = SalesService::totals([
    ['quantity' => 2, 'unit_price' => 50],
], 10, 5);
check($totals['subtotal'] === 100.0 && $totals['tax'] === 5.0 && $totals['grand'] === 95.0, 'grand total is subtotal minus discount plus tax');
expect(fn () => SalesService::totals([['quantity' => 1, 'unit_price' => 100]], 200, 0), 'negative', 'discount cannot exceed the sale');

$before = ProductionService::available('Tuff Tile');
expect(fn () => SalesService::complete($id, [['product' => 'Tuff Tile', 'quantity' => 99, 'unit_price' => 10]], 0, 0, 'Cash', '0'), 'Not enough', 'sale rolls back when stock is short');
check(abs(ProductionService::available('Tuff Tile') - $before) < 0.001, 'failed sale does not change stock');

$saleId = SalesService::complete(
    $id,
    [['product' => 'Tuff Tile', 'quantity' => 5, 'unit_price' => 20]],
    10,
    5,
    'Cash',
    '50'
);
check(abs(ProductionService::available('Tuff Tile') - 2) < 0.001, 'sale consumes stock across batches');
$items = Database::all('SELECT ProductionID, Quantity FROM SaleItems WHERE SaleID = ? ORDER BY SaleItemID', [$saleId]);
check(count($items) === 2 && (float) $items[0]['Quantity'] === 4.0 && (float) $items[1]['Quantity'] === 1.0, 'sale lines follow oldest production first');
$paid = (float) Database::value('SELECT AmountPaid FROM SalesPayment WHERE SaleID = ?', [$saleId]);
check(abs($paid - 50.0) < 0.001, 'initial sales payment stores only the amount received');
$partialInvoice = SalesService::invoice($saleId);
check(
    $partialInvoice['PaymentStatus'] === 'Partial'
        && abs((float) $partialInvoice['BalanceDue'] - 45.0) < 0.001,
    'partial sale records its outstanding balance'
);
expect(
    fn () => SalesService::recordPayment($saleId, '46', 'Cash'),
    'exceeds the balance',
    'installment cannot exceed the remaining balance'
);
SalesService::recordPayment($saleId, '20', 'Bank Transfer');
SalesService::recordPayment($saleId, '25', 'Cash');
$paidInvoice = SalesService::invoice($saleId);
check(
    $paidInvoice['PaymentStatus'] === 'Paid'
        && abs((float) $paidInvoice['AmountPaid'] - 95.0) < 0.001
        && (float) $paidInvoice['BalanceDue'] === 0.0
        && count($paidInvoice['payments']) === 3,
    'installments append to payment history and close the balance when fully paid'
);
$saleHistory = array_values(array_filter(
    SalesService::history('', 'All Statuses'),
    static fn (array $row): bool => (int) $row['SaleID'] === $saleId
))[0] ?? null;
check(
    $saleHistory !== null && abs((float) $saleHistory['AmountPaid'] - 95.0) < 0.001
        && (float) $saleHistory['BalanceDue'] === 0.0,
    'sales history shows the paid amount and remaining balance'
);
check($paidInvoice['PaymentMethod'] === 'Multiple', 'invoice summarizes multiple payment methods');
check(
    (int) Database::value('SELECT COUNT(*) FROM SalesPayment WHERE SaleID = ? AND PaymentStatus = ?', [$saleId, 'Paid']) === 3,
    'payment ledger reflects the sale status after the final installment'
);
$currentMonthSales = array_values(array_filter(
    SalesService::dashboard()['monthly_chart'],
    static fn (array $row): bool => $row['Label'] === date('M Y')
))[0] ?? null;
check(
    $currentMonthSales !== null && (int) $currentMonthSales['Orders'] === 1
        && abs($currentMonthSales['Revenue'] - 95.0) < 0.001,
    'sales dashboard chart summarizes monthly orders and revenue'
);

$pendingSaleId = SalesService::complete(
    $id,
    [['product' => 'Tuff Tile', 'quantity' => 1, 'unit_price' => 20]],
    0,
    0,
    'Cash',
    '0'
);
$pendingInvoice = SalesService::invoice($pendingSaleId);
check(
    $pendingInvoice['PaymentStatus'] === 'Pending'
        && (float) $pendingInvoice['AmountPaid'] === 0.0
        && (float) $pendingInvoice['BalanceDue'] === 20.0
        && $pendingInvoice['payments'] === [],
    'sale with no initial payment has a pending balance and no receipt'
);

Database::execute(
    'UPDATE Sales SET PaymentStatus = ?, PaymentReconciliationRequired = 1 WHERE SaleID = ?',
    ['Partial', $saleId]
);
SalesService::reconcileLegacyPayments($saleId, '70');
$reconciledInvoice = SalesService::invoice($saleId);
check(
    (int) $reconciledInvoice['PaymentReconciliationRequired'] === 0
        && $reconciledInvoice['PaymentStatus'] === 'Partial'
        && abs((float) $reconciledInvoice['AmountPaid'] - 70.0) < 0.001
        && abs((float) $reconciledInvoice['BalanceDue'] - 25.0) < 0.001
        && count($reconciledInvoice['payments']) === 1,
    'legacy partial sale can be reconciled to its verified paid-to-date amount'
);

$firstStock = (float) Database::value('SELECT Quantity FROM Production WHERE ProductionID = ?', [(int) $items[0]['ProductionID']]);
ReturnService::process((int) Database::value('SELECT SaleItemID FROM SaleItems WHERE SaleID = ? ORDER BY SaleItemID LIMIT 1', [$saleId]), '4', 'Damaged', 'Cash', 'cracked');
$afterDamage = (float) Database::value('SELECT Quantity FROM Production WHERE ProductionID = ?', [(int) $items[0]['ProductionID']]);
check(abs($afterDamage - $firstStock) < 0.001, 'damaged returns stay out of stock');
expect(fn () => ReturnService::process((int) Database::value('SELECT SaleItemID FROM SaleItems WHERE SaleID = ? ORDER BY SaleItemID LIMIT 1', [$saleId]), '1', 'Wrong Product', 'Cash', ''), 'exceed', 'a line cannot be returned twice');
$secondItem = (int) Database::value('SELECT SaleItemID FROM SaleItems WHERE SaleID = ? ORDER BY SaleItemID DESC LIMIT 1', [$saleId]);
$secondProduction = (int) $items[1]['ProductionID'];
$secondBefore = (float) Database::value('SELECT Quantity FROM Production WHERE ProductionID = ?', [$secondProduction]);
ReturnService::process($secondItem, '1', 'Customer Request', 'Bank Transfer', '');
$secondAfter = (float) Database::value('SELECT Quantity FROM Production WHERE ProductionID = ?', [$secondProduction]);
check(abs($secondAfter - ($secondBefore + 1)) < 0.001, 'good returns restore the original batch');

$midday = date('Y-m-d') . ' 15:00:00';
Database::execute('UPDATE Production SET Date = ? WHERE ProductionID = ?', [$midday, (int) $items[0]['ProductionID']]);
$report = ReportService::owner(date('Y-m-d'), date('Y-m-d'), 'Production');
check($report !== [], 'report range includes records later on the end date');
$paymentReport = ReportService::owner(date('Y-m-d'), date('Y-m-d'), 'Payment');
check(
    count(array_filter($paymentReport, static fn (array $row): bool => $row['Name'] === 'Recycled Aggregate')) > 0,
    'owner payment report includes payments in the selected date range'
);

$sql = BackupService::sql();
check(str_contains($sql, 'INSERT INTO Customers') && str_contains($sql, 'Amina Khan'), 'backup exports customer rows');

$_SESSION['user'] = ['kind' => 'staff', 'id' => 1, 'username' => 'seller', 'name' => 'Sales One', 'role' => 'Sales Person'];
$_SERVER['REQUEST_METHOD'] = 'GET';
$_SERVER['REQUEST_URI'] = '/owner';
$_SERVER['SCRIPT_NAME'] = '/index.php';
ob_start();
$router = new Router();
register_routes($router);
$router->dispatch('GET', '/owner');
$page = ob_get_clean();
check(str_contains($page, 'Not allowed'), 'sales role cannot open the owner dashboard');
check(http_response_code() === 403, 'forbidden status is 403');

http_response_code(200);
$_SESSION['csrf'] = 'quick-add-test-token';
$_POST = ['_csrf' => 'quick-add-test-token', 'name' => 'Quick Add Customer', 'phone' => '', 'address' => ''];
$_SERVER['REQUEST_METHOD'] = 'POST';
ob_start();
$router->dispatch('POST', '/sales/customers/quick-add');
$quickCustomer = json_decode(ob_get_clean(), true);
check(
    is_array($quickCustomer) && ($quickCustomer['item']['name'] ?? '') === 'Quick Add Customer'
        && (int) ($quickCustomer['item']['id'] ?? 0) > 0,
    'sales quick-add endpoint creates a customer and returns its option data'
);

$_POST = ['_csrf' => 'quick-add-test-token', 'name' => 'Quick Add Product', 'unit' => 'Piece', 'unit_price' => '12.50'];
ob_start();
$router->dispatch('POST', '/sales/products/quick-add');
$quickProduct = json_decode(ob_get_clean(), true);
check(
    is_array($quickProduct) && ($quickProduct['item']['name'] ?? '') === 'Quick Add Product'
        && ($quickProduct['item']['unit'] ?? '') === 'Piece'
        && (float) ($quickProduct['item']['unit_price'] ?? 0) === 12.5
        && (int) ($quickProduct['item']['id'] ?? 0) > 0,
    'sales quick-add endpoint creates a product and returns its option data'
);

$_SERVER['REQUEST_URI'] = '/sales/new';
ob_start();
Http::render('sales/new', [
    'title' => 'New sale',
    'customers' => [],
    'products' => [
        ['ProductName' => 'Priced Product', 'Quantity' => 4, 'Unit' => 'Piece', 'UnitPrice' => 12.5],
        ['ProductName' => 'Unpriced Product', 'Quantity' => 2, 'Unit' => 'Piece', 'UnitPrice' => null],
    ],
    'catalog' => [
        ['Name' => 'Priced Product', 'Unit' => 'Piece', 'UnitPrice' => 12.5],
        ['Name' => 'Unpriced Product', 'Unit' => 'Piece', 'UnitPrice' => null],
    ],
    'cart' => ['customer_id' => 0, 'lines' => []],
    'completed' => [],
    'totals' => ['subtotal' => 0, 'grand' => 0],
]);
$page = ob_get_clean();
check(
    str_contains($page, 'data-open-quick-add="customer"')
        && str_contains($page, 'data-open-quick-add="product"')
        && str_contains($page, '<dialog class="quick-add-dialog"')
        && str_contains($page, 'data-unit-price="12.5"')
        && str_contains($page, 'Unpriced Product (Piece) — Set price first')
        && str_contains($page, 'Rs 12.50 / Piece')
        && str_contains($page, 'Unit price not set'),
    'new sale shows stock prices and only enables priced products'
);

$_SERVER['REQUEST_URI'] = '/sales/products';
ob_start();
Http::render('sales/products', ['title' => 'Products', 'rows' => [], 'search' => '', 'filter' => 'All Products']);
$page = ob_get_clean();
check(str_contains($page, 'href="/sales">Back</a>'), 'sales pages link back to the sales dashboard');
check(strpos($page, 'href="/sales">Back</a>') > strpos($page, '</section>'), 'sales page back button appears after its content');
check(!str_contains($page, 'href="/sales">Dashboard</a>'), 'sales sidebar omits the dashboard link');

ob_start();
Http::render('sales/invoice', ['title' => 'Invoice INV-1', 'sale' => [
    'SaleID' => 1, 'InvoiceNo' => 'INV-1', 'SaleDate' => date('Y-m-d'), 'CustomerName' => 'Customer',
    'PaymentMethod' => 'Cash', 'PaymentStatus' => 'Pending', 'PaymentReconciliationRequired' => 0,
    'AmountPaid' => 0, 'BalanceDue' => 10, 'payments' => [], 'items' => [],
    'SubTotal' => 10, 'Discount' => 0, 'Tax' => 0, 'GrandTotal' => 10,
]], 'print');
$page = ob_get_clean();
check(str_contains($page, 'href="/sales">Back</a>'), 'invoice links back to the sales dashboard');
$actionsStart = strpos($page, '<div class="actions invoice-actions no-print">');
$actionsEnd = $actionsStart === false ? false : strpos($page, '</div>', $actionsStart);
$actionsMarkup = $actionsStart !== false && $actionsEnd !== false
    ? substr($page, $actionsStart, $actionsEnd - $actionsStart)
    : '';
check(
    str_contains($actionsMarkup, 'Print invoice') && str_contains($actionsMarkup, '>Back</a>'),
    'invoice print and back buttons appear together'
);
check(str_contains($page, 'class="payment-history no-print"'), 'payment history is hidden from the printed invoice');
check(str_contains($page, '<h3>Update payment</h3>') && str_contains($page, '>Update payment</button>'), 'invoice payment action is labeled Update payment');

$_SERVER['REQUEST_URI'] = '/sales/returns';
unset($_SESSION['old']);
ob_start();
Http::render('sales/returns', [
    'title' => 'Returns',
    'number' => 'INV-TEST',
    'lookupMessage' => null,
    'invoice' => [
        'InvoiceNo' => 'INV-TEST',
        'CustomerName' => 'Test Customer',
        'SaleDate' => date('Y-m-d'),
        'PaymentMethod' => 'Cash',
        'GrandTotal' => 60,
        'items' => [[
            'SaleItemID' => 1,
            'ProductName' => 'Tuff Tile',
            'Quantity' => 3,
            'ReturnedQty' => 1,
            'UnitPrice' => 20,
        ]],
    ],
    'history' => [],
]);
$page = ob_get_clean();
check(str_contains($page, 'aria-current="page">Returns</a>'), 'returns page is marked active in the sales sidebar');
check(str_contains($page, '<h2>Return sale: INV-TEST</h2>'), 'returns page presents the selected sale as a return form');
check(str_contains($page, 'data-available-qty="2"'), 'return form exposes the remaining returnable quantity');
check(str_contains($page, 'data-toggle-radio'), 'return item selection can be toggled off');
check(str_contains($page, 'name="reason"') && str_contains($page, 'name="method"'), 'return form includes reason and refund method');

$_SERVER['REQUEST_URI'] = '/sales';
ob_start();
Http::render('sales/dashboard', ['title' => 'Sales dashboard', 'data' => [
    'sales' => 0, 'revenue' => 0, 'orders' => 0, 'low_stock' => 0, 'recent' => [], 'monthly_chart' => [],
]]);
$page = ob_get_clean();
check(!str_contains($page, 'Back to dashboard'), 'sales dashboard does not show a back button');

echo "\n{$passed} passed, {$failed} failed\n";
$report = ob_get_clean();
echo $report;
@unlink($database);
exit($failed === 0 ? 0 : 1);
