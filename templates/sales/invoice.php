<?php use Fms\Catalog; use Fms\Http; ?>
<article class="invoice">
    <h1><?= Http::e($companyName) ?></h1>
    <h2>SALES INVOICE</h2>
    <div class="invoice-meta">
        <div>Invoice No: <?= Http::e($sale['InvoiceNo']) ?></div>
        <div>Date: <?= Http::e(date('d-m-Y', strtotime((string) $sale['SaleDate']))) ?></div>
        <div>Customer: <?= Http::e($sale['CustomerName']) ?></div>
        <div>Payment: <?= Http::e($sale['PaymentMethod'] ?: 'Pending') ?></div>
        <div>Status: <?= (int) $sale['PaymentReconciliationRequired'] === 1 ? 'Reconciliation required' : Http::e($sale['PaymentStatus']) ?></div>
    </div>
    <table>
        <thead><tr><th>Product</th><th>Qty</th><th>Price</th><th>Amount</th></tr></thead>
        <tbody>
        <?php foreach ($sale['items'] as $item): ?>
            <tr>
                <td><?= Http::e($item['ProductName']) ?></td>
                <td><?= Http::e(Http::qty($item['Quantity'])) ?></td>
                <td><?= Http::e(number_format((float) $item['UnitPrice'], 2)) ?></td>
                <td><?= Http::e(number_format((float) $item['TotalAmount'], 2)) ?></td>
            </tr>
        <?php endforeach; ?>
        </tbody>
    </table>
    <div class="totals">
        <div><span>Subtotal</span><span>Rs. <?= Http::e(number_format((float) $sale['SubTotal'], 2)) ?></span></div>
        <div><span>Discount</span><span>Rs. <?= Http::e(number_format((float) $sale['Discount'], 2)) ?></span></div>
        <div><span>Tax</span><span>Rs. <?= Http::e(number_format((float) $sale['Tax'], 2)) ?></span></div>
        <div><strong>Grand Total</strong><strong>Rs. <?= Http::e(number_format((float) $sale['GrandTotal'], 2)) ?></strong></div>
        <div><span>Paid so far</span><span><?= $sale['AmountPaid'] === null ? 'Reconciliation required' : 'Rs. ' . Http::e(number_format((float) $sale['AmountPaid'], 2)) ?></span></div>
        <div><strong>Balance due</strong><strong><?= $sale['BalanceDue'] === null ? 'Reconciliation required' : 'Rs. ' . Http::e(number_format((float) $sale['BalanceDue'], 2)) ?></strong></div>
    </div>
    <section class="payment-history no-print">
        <h3>Payment history</h3>
        <?php if ((int) $sale['PaymentReconciliationRequired'] === 1): ?>
            <p class="note">This older partial sale has no recorded payment amount. Reconcile it before accepting another payment.</p>
        <?php else: ?>
            <div class="table-wrap">
                <table>
                    <thead><tr><th>Date</th><th>Method</th><th>Amount</th></tr></thead>
                    <tbody>
                    <?php foreach ($sale['payments'] as $payment): ?>
                        <tr>
                            <td><?= Http::e($payment['PaymentDate']) ?></td>
                            <td><?= Http::e($payment['PaymentMethod']) ?></td>
                            <td><?= Http::e(Http::money($payment['AmountPaid'])) ?></td>
                        </tr>
                    <?php endforeach; ?>
                    <?php if ($sale['payments'] === []): ?><tr><td colspan="3">No payments recorded.</td></tr><?php endif; ?>
                    </tbody>
                </table>
            </div>
        <?php endif; ?>
    </section>
    <section class="no-print payment-entry">
        <?php if ((int) $sale['PaymentReconciliationRequired'] === 1): ?>
            <h3>Reconcile previous payments</h3>
            <p class="note">Enter the verified total amount already received for this sale, not a new installment.</p>
            <form method="post" action="<?= Http::e(Http::url('/sales/invoice')) ?>" class="form-grid">
                <?= Http::csrfField() ?>
                <input type="hidden" name="action" value="reconcile_payments">
                <input type="hidden" name="sale_id" value="<?= Http::e((string) $sale['SaleID']) ?>">
                <label>Total already received (Rs)
                    <input name="amount_paid_to_date" type="number" min="0" max="<?= Http::e((string) $sale['GrandTotal']) ?>" step="0.01" required>
                </label>
                <button type="submit">Save verified amount</button>
            </form>
        <?php elseif ((float) $sale['BalanceDue'] > 0): ?>
            <h3>Update payment</h3>
            <p class="note">Balance due: <?= Http::e(Http::money($sale['BalanceDue'])) ?></p>
            <form method="post" action="<?= Http::e(Http::url('/sales/invoice')) ?>" class="form-grid">
                <?= Http::csrfField() ?>
                <input type="hidden" name="action" value="record_payment">
                <input type="hidden" name="sale_id" value="<?= Http::e((string) $sale['SaleID']) ?>">
                <label>Amount received (Rs)
                    <input name="amount" type="number" min="0.01" max="<?= Http::e((string) $sale['BalanceDue']) ?>" step="0.01" required>
                </label>
                <label>Payment method
                    <select name="method" required>
                        <option value="">Select payment method...</option>
                        <?php foreach (Catalog::PAYMENT_METHODS as $method): ?>
                            <option value="<?= Http::e($method) ?>"><?= Http::e($method) ?></option>
                        <?php endforeach; ?>
                    </select>
                </label>
                <button type="submit">Update payment</button>
            </form>
        <?php endif; ?>
    </section>
    <p style="text-align:center">Thank you for your business!</p>
    <div class="actions invoice-actions no-print">
        <button type="button" onclick="window.print()">Print invoice</button>
        <a class="button secondary" href="<?= Http::e(Http::url('/sales')) ?>">Back</a>
    </div>
</article>
