<?php use Fms\Catalog; use Fms\Http; ?>
<section class="panel return-lookup">
    <h2>Find a sale to return</h2>
    <p class="note">Enter the invoice number to review the sale and start a return.</p>
    <form method="get" class="form-grid">
        <label>Invoice number
            <input name="invoice" required value="<?= Http::e($number) ?>" autocomplete="off">
        </label>
        <div class="actions search-actions">
            <button type="submit">Search</button>
            <a class="button secondary" href="<?= Http::e(Http::url('/sales/returns')) ?>">Clear</a>
        </div>
    </form>
    <?php if ($lookupMessage): ?><p class="alert error" role="alert"><?= Http::e($lookupMessage) ?></p><?php endif; ?>
</section>

<?php if ($invoice): ?>
    <section class="panel return-sale">
        <h2>Return sale: <?= Http::e($invoice['InvoiceNo']) ?></h2>
        <dl class="return-summary">
            <div><dt>Customer</dt><dd><?= Http::e($invoice['CustomerName']) ?></dd></div>
            <div><dt>Sale date</dt><dd><?= Http::e($invoice['SaleDate']) ?></dd></div>
            <div><dt>Payment method</dt><dd><?= Http::e($invoice['PaymentMethod']) ?></dd></div>
            <div><dt>Original total</dt><dd><?= Http::e(Http::money($invoice['GrandTotal'])) ?></dd></div>
        </dl>
        <?php if ($invoice['items'] === []): ?>
            <p class="note">This invoice has no sale items available to return.</p>
        <?php else: ?>
            <form method="post" class="stack return-form" data-return-form>
                <?= Http::csrfField() ?>
                <input type="hidden" name="action" value="process">
                <input type="hidden" name="invoice" value="<?= Http::e($invoice['InvoiceNo']) ?>">
                <h3>Choose an item to return</h3>
                <p class="note">Select a product. The return quantity starts at the remaining quantity available to return.</p>
                <div class="table-wrap">
                    <table>
                        <caption>Items on this invoice</caption>
                        <thead><tr><th>Select</th><th>Product</th><th>Sold</th><th>Previously returned</th><th>Available to return</th><th>Unit price</th></tr></thead>
                        <tbody>
                        <?php foreach ($invoice['items'] as $item): ?>
                            <?php $available = max(0, (float) $item['Quantity'] - (float) $item['ReturnedQty']); ?>
                            <tr>
                                <td>
                                    <input type="radio" name="sale_item_id" data-toggle-radio value="<?= Http::e($item['SaleItemID']) ?>"
                                        data-unit-price="<?= Http::e($item['UnitPrice']) ?>"
                                        data-available-qty="<?= Http::e(Http::qty($available)) ?>"
                                        <?= (int) Http::old('sale_item_id') === (int) $item['SaleItemID'] ? 'checked' : '' ?>
                                        <?= $available <= 0 ? 'disabled' : '' ?>
                                        required aria-label="Return <?= Http::e($item['ProductName']) ?>">
                                </td>
                                <td><?= Http::e($item['ProductName']) ?></td>
                                <td><?= Http::e(Http::qty($item['Quantity'])) ?></td>
                                <td><?= Http::e(Http::qty($item['ReturnedQty'])) ?></td>
                                <td><?= $available > 0 ? Http::e(Http::qty($available)) : 'Fully returned' ?></td>
                                <td><?= Http::e(Http::money($item['UnitPrice'])) ?></td>
                            </tr>
                        <?php endforeach; ?>
                        </tbody>
                    </table>
                </div>
                <div class="form-grid return-fields">
                    <label>Return quantity
                        <input type="number" name="quantity" data-return-qty min="1" step="1" inputmode="numeric"
                            value="<?= Http::e(Http::old('quantity')) ?>" placeholder="Select an item" required>
                    </label>
                    <label>Estimated refund
                        <input type="text" data-refund readonly value="0.00">
                    </label>
                    <label>Reason
                        <select name="reason" required>
                            <option value="">Select reason...</option>
                            <?php foreach (Catalog::RETURN_REASONS as $reason): ?>
                                <option value="<?= Http::e($reason) ?>"<?= Http::old('reason') === $reason ? ' selected' : '' ?>><?= Http::e($reason) ?></option>
                            <?php endforeach; ?>
                        </select>
                    </label>
                    <label>Refund method
                        <select name="method" required>
                            <option value="">Select refund method...</option>
                            <?php foreach (Catalog::REFUND_METHODS as $method): ?>
                                <option value="<?= Http::e($method) ?>"<?= Http::old('method') === $method ? ' selected' : '' ?>><?= Http::e($method) ?></option>
                            <?php endforeach; ?>
                        </select>
                    </label>
                </div>
                <label>Notes
                    <textarea name="notes"><?= Http::e(Http::old('notes')) ?></textarea>
                </label>
                <p class="note">Damaged goods are not returned to stock. Other return reasons add the returned quantity back to inventory.</p>
                <div class="actions">
                    <button type="submit">Process return</button>
                </div>
            </form>
        <?php endif; ?>
    </section>
<?php endif; ?>

<section class="panel return-history">
    <h2>Return history</h2>
    <div class="table-wrap">
        <table>
            <thead><tr><th>Customer</th><th>Product</th><th>Quantity</th><th>Refund</th><th>Method</th><th>Reason</th><th>Date</th></tr></thead>
            <tbody>
            <?php foreach ($history as $row): ?>
                <tr>
                    <td><?= Http::e($row['CustomerName']) ?></td>
                    <td><?= Http::e($row['ProductName']) ?></td>
                    <td><?= Http::e(Http::qty($row['Quantity'])) ?></td>
                    <td><?= Http::e(Http::money($row['RefundAmount'])) ?></td>
                    <td><?= Http::e($row['RefundMethod']) ?></td>
                    <td><?= Http::e($row['Reason']) ?></td>
                    <td><?= Http::e($row['ReturnDate']) ?></td>
                </tr>
            <?php endforeach; ?>
            <?php if ($history === []): ?><tr><td colspan="7">No returns have been processed yet.</td></tr><?php endif; ?>
            </tbody>
        </table>
    </div>
</section>
<script>
const returnForm = document.querySelector("[data-return-form]");
if (returnForm) {
    const quantity = returnForm.querySelector("[data-return-qty]");
    const refund = returnForm.querySelector("[data-refund]");
    const items = returnForm.querySelectorAll("[data-unit-price]");
    const updateRefund = function () {
        const amount = Number(quantity.value || "0") * Number(quantity.dataset.price || "0");
        refund.value = Number.isFinite(amount) ? amount.toFixed(2) : "0.00";
    };
    const syncSelection = function (useDefaultQuantity) {
        const selected = returnForm.querySelector("[name=sale_item_id]:checked");
        if (!selected) {
            quantity.value = "";
            quantity.removeAttribute("max");
            delete quantity.dataset.price;
            updateRefund();
            return;
        }
        quantity.max = selected.dataset.availableQty;
        quantity.dataset.price = selected.dataset.unitPrice;
        if (useDefaultQuantity) quantity.value = selected.dataset.availableQty;
        updateRefund();
    };
    items.forEach(function (item) {
        item.addEventListener("change", function () {
            syncSelection(true);
        });
    });
    syncSelection(false);
    quantity.addEventListener("input", updateRefund);
}
</script>
