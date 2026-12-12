<?php
declare(strict_types=1);

namespace Fms\Services;

use Fms\Audit;
use Fms\Auth;
use Fms\Catalog;
use Fms\Database;
use Fms\Http;
use Fms\Schema;
use Fms\ValidationException;

final class SalesService
{
    public static function totals(array $lines, float $discount, float $taxPercent): array
    {
        if ($discount < 0 || $taxPercent < 0) {
            throw new ValidationException('Discount and tax cannot be negative.');
        }
        $subtotal = 0.0;
        foreach ($lines as $line) {
            $subtotal += (float) $line['quantity'] * (float) $line['unit_price'];
        }
        $subtotal = round($subtotal, 2);
        $discount = round($discount, 2);
        $tax = round($subtotal * $taxPercent / 100, 2);
        $grand = round($subtotal - $discount + $tax, 2);
        if ($grand < 0) {
            throw new ValidationException('Grand total cannot be negative. Reduce the discount.');
        }
        return [
            'subtotal' => $subtotal,
            'discount' => $discount,
            'tax' => $tax,
            'tax_percent' => $taxPercent,
            'grand' => $grand,
        ];
    }

    public static function cart(): array
    {
        $cart = $_SESSION['cart'] ?? ['customer_id' => 0, 'lines' => []];
        if (!isset($cart['lines']) || !is_array($cart['lines'])) {
            $cart = ['customer_id' => 0, 'lines' => []];
        }
        return $cart;
    }

    public static function saveCart(array $cart): void
    {
        $_SESSION['cart'] = $cart;
    }

    public static function clearCart(): void
    {
        unset($_SESSION['cart']);
    }

    public static function addToCart(int $customerId, string $product, string $quantityText, string $priceText): void
    {
        if ($customerId <= 0 || Database::one('SELECT CustomerID FROM Customers WHERE CustomerID = ?', [$customerId]) === null) {
            throw new ValidationException('Select customer.');
        }
        $knownProduct = ProductService::find($product);
        if ($knownProduct === null) {
            throw new ValidationException('Select product.');
        }
        if ($knownProduct['UnitPrice'] === null) {
            throw new ValidationException('Set a unit price for this product before adding it to a sale.');
        }
        if (!preg_match('/^\d+$/', $quantityText)) {
            throw new ValidationException('Enter valid quantity.');
        }
        $quantity = (int) $quantityText;
        if ($quantity <= 0) {
            throw new ValidationException('Enter valid quantity.');
        }
        if (!is_numeric($priceText) || (float) $priceText < 0) {
            throw new ValidationException('Enter valid price.');
        }
        $price = round((float) $priceText, 2);
        $cart = self::cart();
        if ($cart['lines'] !== [] && (int) $cart['customer_id'] !== $customerId) {
            throw new ValidationException(
                "You cannot change the customer while the cart contains products.\n\nPlease remove all products from the cart before changing the customer."
            );
        }
        $already = 0;
        foreach ($cart['lines'] as $line) {
            if ($line['product'] === $product) {
                $already += (int) $line['quantity'];
            }
        }
        $available = ProductionService::available($product);
        if ($already + $quantity > $available + 0.00001) {
            throw new ValidationException('Not enough stock available.');
        }
        $merged = false;
        foreach ($cart['lines'] as &$line) {
            if ($line['product'] === $product && abs((float) $line['unit_price'] - $price) < 0.001) {
                $line['quantity'] += $quantity;
                $merged = true;
                break;
            }
        }
        unset($line);
        if (!$merged) {
            $cart['lines'][] = [
                'product' => $product,
                'quantity' => $quantity,
                'unit_price' => $price,
            ];
        }
        $cart['customer_id'] = $customerId;
        self::saveCart($cart);
    }

    public static function removeFromCart(int $index, string $quantityText): void
    {
        $cart = self::cart();
        if (!isset($cart['lines'][$index])) {
            throw new ValidationException('Select a product from cart first.');
        }
        $current = (int) $cart['lines'][$index]['quantity'];
        if ($quantityText === '') {
            array_splice($cart['lines'], $index, 1);
        } else {
            if (!preg_match('/^\d+$/', $quantityText) || (int) $quantityText <= 0) {
                throw new ValidationException('Enter a valid quantity.');
            }
            $remove = (int) $quantityText;
            if ($remove > $current) {
                throw new ValidationException("Cannot remove {$remove}. Only {$current} unit(s) in cart.");
            }
            if ($remove === $current) {
                array_splice($cart['lines'], $index, 1);
            } else {
                $cart['lines'][$index]['quantity'] = $current - $remove;
            }
        }
        if ($cart['lines'] === []) {
            $cart['customer_id'] = 0;
        }
        self::saveCart($cart);
    }

    public static function availableProducts(): array
    {
        return Database::all(
            'SELECT pr.ProductName, SUM(pr.Quantity) AS Quantity, p.Unit, p.UnitPrice
             FROM Production pr
             LEFT JOIN Products p ON p.Name = pr.ProductName
             WHERE pr.Quantity > 0
             GROUP BY pr.ProductName, p.Unit, p.UnitPrice
             ORDER BY pr.ProductName'
        );
    }

    public static function recent(int $limit = 10): array
    {
        self::ensurePaymentReconciliation();
        return Database::all(
            'SELECT s.InvoiceNo, c.CustomerName, s.SaleDate, s.GrandTotal,
                    s.PaymentStatus, s.PaymentReconciliationRequired
             FROM Sales s
             LEFT JOIN Customers c ON s.CustomerID = c.CustomerID
             ORDER BY s.SaleDate DESC
             LIMIT ' . (int) $limit
        );
    }

    public static function history(string $search, string $status): array
    {
        self::ensurePaymentReconciliation();
        $sql = 'SELECT s.SaleID, s.InvoiceNo, c.CustomerName, s.SaleDate, s.SubTotal, s.Discount,
                       s.Tax, s.GrandTotal, s.PaymentMethod, s.PaymentStatus,
                       s.PaymentReconciliationRequired, ROUND(COALESCE(p.TotalPaid, 0), 2) AS AmountPaid,
                       CASE WHEN s.PaymentReconciliationRequired = 1 THEN NULL
                            WHEN s.GrandTotal - COALESCE(p.TotalPaid, 0) > 0
                            THEN ROUND(s.GrandTotal - COALESCE(p.TotalPaid, 0), 2) ELSE 0 END AS BalanceDue
                FROM Sales s
                LEFT JOIN Customers c ON s.CustomerID = c.CustomerID
                LEFT JOIN (
                    SELECT SaleID, SUM(AmountPaid) AS TotalPaid
                    FROM SalesPayment
                    GROUP BY SaleID
                ) p ON p.SaleID = s.SaleID
                WHERE 1 = 1';
        $params = [];
        if ($search !== '') {
            $sql .= ' AND (s.InvoiceNo LIKE ? ESCAPE \'\\\' OR c.CustomerName LIKE ? ESCAPE \'\\\')';
            $like = Http::like($search);
            $params[] = $like;
            $params[] = $like;
        }
        if ($status !== '' && $status !== 'All Statuses') {
            if (!in_array($status, Catalog::PAYMENT_STATUSES, true)) {
                throw new ValidationException('Unknown payment status.');
            }
            $sql .= ' AND s.PaymentStatus = ?';
            $params[] = $status;
        }
        $sql .= ' ORDER BY s.SaleDate DESC';
        return Database::all($sql, $params);
    }

    public static function complete(
        int $customerId,
        array $lines,
        float $discount,
        float $taxPercent,
        string $method,
        string $amountReceivedText
    ): int {
        self::ensurePaymentReconciliation();
        if ($customerId <= 0 || Database::one('SELECT CustomerID FROM Customers WHERE CustomerID = ?', [$customerId]) === null) {
            throw new ValidationException('Select customer.');
        }
        if ($lines === []) {
            throw new ValidationException('Cart is empty.');
        }
        if (!in_array($method, Catalog::PAYMENT_METHODS, true)) {
            throw new ValidationException('Select payment details.');
        }
        $totals = self::totals($lines, $discount, $taxPercent);
        $amountReceived = self::paymentAmount($amountReceivedText, true);
        if ($amountReceived > $totals['grand']) {
            throw new ValidationException('Amount received cannot exceed the sale total.');
        }
        $status = self::paymentStatus($totals['grand'], $amountReceived);
        try {
            $saleId = Database::transaction(function () use ($customerId, $lines, $totals, $method, $status, $amountReceived): int {
                $invoice = 'INV-' . date('YmdHis') . random_int(1000, 9999);
                Database::execute(
                    'INSERT INTO Sales
                        (InvoiceNo, CustomerID, SaleDate, SubTotal, Discount, Tax, GrandTotal, PaymentStatus, PaymentMethod)
                     VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?)',
                    [
                        $invoice,
                        $customerId,
                        date('Y-m-d H:i:s'),
                        $totals['subtotal'],
                        $totals['discount'],
                        $totals['tax'],
                        $totals['grand'],
                        $status,
                        $method,
                    ]
                );
                $saleId = (int) Database::pdo()->lastInsertId();
                foreach ($lines as $line) {
                    self::allocateLine($saleId, (string) $line['product'], (int) $line['quantity'], (float) $line['unit_price']);
                }
                if ($amountReceived > 0) {
                    Database::execute(
                        'INSERT INTO SalesPayment (SaleID, AmountPaid, PaymentMethod, PaymentDate, PaymentStatus)
                         VALUES (?, ?, ?, ?, ?)',
                        [$saleId, $amountReceived, $method, date('Y-m-d H:i:s'), $status]
                    );
                }
                return $saleId;
            });
        } catch (ValidationException $e) {
            Audit::add(Auth::username(), 'SALE', 'Sales Dashboard', $e->getMessage(), 'Failure');
            throw $e;
        } catch (\Throwable $e) {
            Audit::add(Auth::username(), 'SALE', 'Sales Dashboard', $e->getMessage(), 'Failure');
            throw new ValidationException('Sale failed: ' . $e->getMessage());
        }
        Audit::add(Auth::username(), 'SALE', 'Sales Dashboard', "Completed sale ID {$saleId}", 'Success');
        self::clearCart();
        $_SESSION['last_sale_id'] = $saleId;
        return $saleId;
    }

    public static function recordPayment(int $saleId, string $amountText, string $method): void
    {
        self::ensurePaymentReconciliation();
        $amount = self::paymentAmount($amountText, false);
        if (!in_array($method, Catalog::PAYMENT_METHODS, true)) {
            throw new ValidationException('Select a payment method.');
        }

        $status = Database::transaction(function () use ($saleId, $amount, $method): string {
            $sale = self::lockedSale($saleId);
            if ($sale === null) {
                throw new ValidationException('Sale not found.');
            }
            if ((int) $sale['PaymentReconciliationRequired'] === 1) {
                throw new ValidationException('Reconcile the previous payment amount before recording another payment.');
            }
            $paid = round((float) Database::value(
                'SELECT COALESCE(SUM(AmountPaid), 0) FROM SalesPayment WHERE SaleID = ?',
                [$saleId]
            ), 2);
            $balance = round((float) $sale['GrandTotal'] - $paid, 2);
            if ($balance <= 0 || $amount > $balance) {
                throw new ValidationException('Payment exceeds the balance due of ' . Http::money(max(0, $balance)) . '.');
            }
            $status = self::paymentStatus((float) $sale['GrandTotal'], round($paid + $amount, 2));
            Database::execute(
                'INSERT INTO SalesPayment (SaleID, AmountPaid, PaymentMethod, PaymentDate, PaymentStatus)
                 VALUES (?, ?, ?, ?, ?)',
                [$saleId, $amount, $method, date('Y-m-d H:i:s'), $status]
            );
            Database::execute(
                'UPDATE SalesPayment SET PaymentStatus = ? WHERE SaleID = ?',
                [$status, $saleId]
            );
            $methods = Database::all('SELECT DISTINCT PaymentMethod FROM SalesPayment WHERE SaleID = ?', [$saleId]);
            $methodSummary = count($methods) === 1 ? (string) $methods[0]['PaymentMethod'] : 'Multiple';
            Database::execute(
                'UPDATE Sales SET PaymentStatus = ?, PaymentMethod = ? WHERE SaleID = ?',
                [$status, $methodSummary, $saleId]
            );
            return $status;
        });

        Audit::add(Auth::username(), 'PAYMENT', 'Sales', "Recorded payment of Rs {$amount} for sale ID {$saleId} ({$status})", 'Success');
    }

    public static function reconcileLegacyPayments(int $saleId, string $amountPaidText): void
    {
        self::ensurePaymentReconciliation();
        $amountPaid = self::paymentAmount($amountPaidText, true);

        Database::transaction(function () use ($saleId, $amountPaid): void {
            $sale = self::lockedSale($saleId);
            if ($sale === null) {
                throw new ValidationException('Sale not found.');
            }
            if ((int) $sale['PaymentReconciliationRequired'] !== 1) {
                throw new ValidationException('This sale does not need payment reconciliation.');
            }
            $grandTotal = (float) $sale['GrandTotal'];
            if ($amountPaid > $grandTotal) {
                throw new ValidationException('Amount paid cannot exceed the sale total.');
            }

            $status = self::paymentStatus($grandTotal, $amountPaid);
            $payments = Database::all(
                'SELECT SalesPaymentID FROM SalesPayment WHERE SaleID = ? ORDER BY SalesPaymentID',
                [$saleId]
            );
            if ($amountPaid === 0.0) {
                Database::execute('DELETE FROM SalesPayment WHERE SaleID = ?', [$saleId]);
            } elseif ($payments !== []) {
                $firstPaymentId = (int) $payments[0]['SalesPaymentID'];
                Database::execute(
                    'UPDATE SalesPayment SET AmountPaid = ?, PaymentStatus = ? WHERE SalesPaymentID = ?',
                    [$amountPaid, $status, $firstPaymentId]
                );
                for ($i = 1; $i < count($payments); $i++) {
                    Database::execute('DELETE FROM SalesPayment WHERE SalesPaymentID = ?', [(int) $payments[$i]['SalesPaymentID']]);
                }
            } else {
                Database::execute(
                    'INSERT INTO SalesPayment (SaleID, AmountPaid, PaymentMethod, PaymentDate, PaymentStatus)
                     VALUES (?, ?, ?, ?, ?)',
                    [$saleId, $amountPaid, (string) $sale['PaymentMethod'], (string) $sale['SaleDate'], $status]
                );
            }
            $methods = Database::all('SELECT DISTINCT PaymentMethod FROM SalesPayment WHERE SaleID = ?', [$saleId]);
            $methodSummary = count($methods) === 1
                ? (string) $methods[0]['PaymentMethod']
                : (count($methods) > 1 ? 'Multiple' : (string) $sale['PaymentMethod']);
            Database::execute(
                'UPDATE Sales
                 SET PaymentStatus = ?, PaymentMethod = ?, PaymentReconciliationRequired = 0
                 WHERE SaleID = ?',
                [$status, $methodSummary, $saleId]
            );
        });

        Audit::add(Auth::username(), 'PAYMENT', 'Sales', "Reconciled recorded payments for sale ID {$saleId}", 'Success');
    }

    private static function allocateLine(int $saleId, string $product, int $quantity, float $price): void
    {
        $knownProduct = ProductService::find($product);
        if ($knownProduct === null || $quantity <= 0) {
            throw new ValidationException('Select product.');
        }
        if ($knownProduct['UnitPrice'] === null) {
            throw new ValidationException('Set a unit price for this product before completing the sale.');
        }
        $rows = Database::all(
            'SELECT ProductionID, Quantity FROM Production
             WHERE ProductName = ? AND Quantity > 0
             ORDER BY ProductionID',
            [$product]
        );
        $remaining = $quantity;
        $slices = [];
        foreach ($rows as $row) {
            if ($remaining <= 0) {
                break;
            }
            $have = (float) $row['Quantity'];
            $take = (int) min($remaining, (int) floor($have + 0.00001));
            if ($take > 0) {
                $slices[] = [(int) $row['ProductionID'], $take];
                $remaining -= $take;
            }
        }
        if ($remaining > 0) {
            throw new ValidationException('Not enough stock available.');
        }
        foreach ($slices as [$productionId, $take]) {
            $updated = Database::execute(
                'UPDATE Production SET Quantity = Quantity - ? WHERE ProductionID = ? AND Quantity >= ?',
                [$take, $productionId, $take]
            );
            if ($updated !== 1) {
                throw new ValidationException('Not enough stock available.');
            }
            $amount = round($take * $price, 2);
            Database::execute(
                'INSERT INTO SaleItems (SaleID, ProductionID, ProductName, Quantity, UnitPrice, TotalAmount)
                 VALUES (?, ?, ?, ?, ?, ?)',
                [$saleId, $productionId, $product, $take, $price, $amount]
            );
        }
    }

    public static function findIdByInvoice(string $invoice): ?int
    {
        $id = Database::value('SELECT SaleID FROM Sales WHERE InvoiceNo = ?', [$invoice]);
        if ($id === false || $id === null) {
            return null;
        }
        return (int) $id;
    }

    public static function invoice(int $saleId): ?array
    {
        self::ensurePaymentReconciliation();
        $sale = Database::one(
            'SELECT s.SaleID, s.InvoiceNo, s.SaleDate, c.CustomerName, s.SubTotal, s.Discount,
                    s.Tax, s.GrandTotal, s.PaymentMethod, s.PaymentStatus,
                    s.PaymentReconciliationRequired
             FROM Sales s
             INNER JOIN Customers c ON s.CustomerID = c.CustomerID
             WHERE s.SaleID = ?',
            [$saleId]
        );
        if ($sale === null) {
            return null;
        }
        $sale['payments'] = Database::all(
            'SELECT AmountPaid, PaymentMethod, PaymentDate
             FROM SalesPayment
             WHERE SaleID = ?
             ORDER BY PaymentDate, SalesPaymentID',
            [$saleId]
        );
        if ((int) $sale['PaymentReconciliationRequired'] === 1) {
            $sale['AmountPaid'] = null;
            $sale['BalanceDue'] = null;
            $sale['payments'] = [];
        } else {
            $sale['AmountPaid'] = 0.0;
            foreach ($sale['payments'] as $payment) {
                $sale['AmountPaid'] += (float) $payment['AmountPaid'];
            }
            $sale['AmountPaid'] = round((float) $sale['AmountPaid'], 2);
            $sale['BalanceDue'] = max(0, round((float) $sale['GrandTotal'] - $sale['AmountPaid'], 2));
            $sale['PaymentStatus'] = self::paymentStatus((float) $sale['GrandTotal'], (float) $sale['AmountPaid']);
        }
        $sale['items'] = Database::all(
            'SELECT ProductName, Quantity, UnitPrice, TotalAmount FROM SaleItems WHERE SaleID = ?',
            [$saleId]
        );
        return $sale;
    }

    public static function dashboard(): array
    {
        self::ensurePaymentReconciliation();
        $start = date('Y-m-d') . ' 00:00:00';
        $end = date('Y-m-d', strtotime('+1 day')) . ' 00:00:00';
        $sales = (int) Database::value(
            'SELECT COUNT(*) FROM Sales WHERE SaleDate >= ? AND SaleDate < ?',
            [$start, $end]
        );
        $revenue = (float) Database::value(
            'SELECT COALESCE(SUM(p.AmountPaid), 0)
             FROM SalesPayment p
             INNER JOIN Sales s ON s.SaleID = p.SaleID
             WHERE s.PaymentReconciliationRequired = 0
               AND p.PaymentDate >= ? AND p.PaymentDate < ?',
            [$start, $end]
        );
        $low = (int) Database::value(
            'SELECT COUNT(*) FROM Production WHERE Quantity <= ?',
            [Catalog::DASHBOARD_LOW_STOCK]
        );
        return [
            'sales' => $sales,
            'orders' => $sales,
            'revenue' => $revenue,
            'low_stock' => $low,
            'recent' => self::recent(10),
            'monthly_chart' => self::monthlyChart(),
        ];
    }

    private static function monthlyChart(): array
    {
        $currentMonth = new \DateTimeImmutable(date('Y-m-01'));
        $start = $currentMonth->modify('-5 months')->format('Y-m-d') . ' 00:00:00';
        $end = $currentMonth->modify('+1 month')->format('Y-m-d') . ' 00:00:00';
        $byMonth = [];
        foreach (Database::all(
            'SELECT SUBSTR(SaleDate, 1, 7) AS Month, COUNT(*) AS Orders
             FROM Sales
             WHERE SaleDate >= ? AND SaleDate < ?
             GROUP BY SUBSTR(SaleDate, 1, 7)',
            [$start, $end]
        ) as $row) {
            $byMonth[(string) $row['Month']] = [
                'Orders' => (int) $row['Orders'],
                'Revenue' => 0.0,
            ];
        }
        foreach (Database::all(
            'SELECT SUBSTR(PaymentDate, 1, 7) AS Month, SUM(AmountPaid) AS Revenue
             FROM SalesPayment p
             INNER JOIN Sales s ON s.SaleID = p.SaleID
             WHERE s.PaymentReconciliationRequired = 0
               AND PaymentDate >= ? AND PaymentDate < ?
             GROUP BY SUBSTR(PaymentDate, 1, 7)',
            [$start, $end]
        ) as $row) {
            $key = (string) $row['Month'];
            $byMonth[$key] ??= ['Orders' => 0, 'Revenue' => 0.0];
            $byMonth[$key]['Revenue'] = (float) $row['Revenue'];
        }

        $chart = [];
        for ($offset = 5; $offset >= 0; $offset--) {
            $month = $currentMonth->modify("-{$offset} months");
            $key = $month->format('Y-m');
            $row = $byMonth[$key] ?? [];
            $chart[] = [
                'Label' => $month->format('M Y'),
                'Revenue' => (float) ($row['Revenue'] ?? 0),
                'Orders' => (int) ($row['Orders'] ?? 0),
            ];
        }
        return $chart;
    }

    private static function paymentAmount(string $amountText, bool $allowZero): float
    {
        if (!is_numeric($amountText) || !is_finite((float) $amountText)) {
            throw new ValidationException('Enter a valid payment amount.');
        }
        $amount = round((float) $amountText, 2);
        if ($amount < 0 || (!$allowZero && $amount === 0.0)) {
            throw new ValidationException($allowZero ? 'Payment amount cannot be negative.' : 'Enter an amount greater than zero.');
        }
        return $amount;
    }

    private static function paymentStatus(float $grandTotal, float $amountPaid): string
    {
        $grandTotal = round($grandTotal, 2);
        $amountPaid = round($amountPaid, 2);
        if ($amountPaid >= $grandTotal) {
            return 'Paid';
        }
        return $amountPaid > 0 ? 'Partial' : 'Pending';
    }

    private static function lockedSale(int $saleId): ?array
    {
        $sql = 'SELECT SaleID, SaleDate, GrandTotal, PaymentMethod, PaymentReconciliationRequired
                FROM Sales WHERE SaleID = ?';
        if (Database::driver() === 'mysql') {
            $sql .= ' FOR UPDATE';
        }
        return Database::one($sql, [$saleId]);
    }

    private static function ensurePaymentReconciliation(): void
    {
        Schema::ensureSalesPaymentReconciliation(Database::pdo());
    }
}
