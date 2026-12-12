<?php
use Fms\Catalog;
use Fms\Http;
$customerId = (int) ($cart['customer_id'] ?? 0);
?>
<div class="grid-2">
    <section class="panel">
        <h2>Available stock</h2>
        <ul>
            <?php foreach ($products as $product): ?>
            <li>
                <?= Http::e($product['ProductName']) ?>: <?= Http::e(Http::qty($product['Quantity'])) ?>
                — <?= $product['UnitPrice'] === null
                    ? 'Unit price not set'
                    : Http::e(Http::money($product['UnitPrice']) . ' / ' . $product['Unit']) ?>
            </li>
            <?php endforeach; ?>
            <?php if ($products === []): ?><li>No finished goods in stock.</li><?php endif; ?>
        </ul>
        <form method="post" class="stack">
            <?= Http::csrfField() ?>
            <input type="hidden" name="action" value="add">
            <div class="sale-field">
                <div class="sale-field-label">
                    <label for="sale-customer">Customer</label>
                    <button class="add-inline" type="button" data-open-quick-add="customer" data-customer-endpoint="<?= Http::e(Http::url('/sales/customers/quick-add')) ?>" aria-label="Add customer" title="Add customer">+</button>
                </div>
                <select id="sale-customer" name="customer_id" required>
                    <option value="">Select customer...</option>
                    <?php foreach ($customers as $customer): ?>
                        <option value="<?= Http::e($customer['CustomerID']) ?>"<?= $customerId === (int) $customer['CustomerID'] ? ' selected' : '' ?>><?= Http::e($customer['CustomerName']) ?></option>
                    <?php endforeach; ?>
                </select>
            </div>
            <div class="sale-field">
                <div class="sale-field-label">
                    <label for="sale-product">Product</label>
                    <button class="add-inline" type="button" data-open-quick-add="product" data-product-endpoint="<?= Http::e(Http::url('/sales/products/quick-add')) ?>" aria-label="Add product" title="Add product">+</button>
                </div>
                <select id="sale-product" name="product" required>
                    <option value="">Select product...</option>
                    <?php foreach ($catalog as $product): ?>
                        <option value="<?= Http::e($product['Name']) ?>" data-unit-price="<?= Http::e((string) ($product['UnitPrice'] ?? '')) ?>"<?= $product['UnitPrice'] === null ? ' disabled' : '' ?>><?= Http::e($product['Name']) ?> (<?= Http::e($product['Unit']) ?>)<?= $product['UnitPrice'] === null ? ' — Set price first' : '' ?></option>
                    <?php endforeach; ?>
                </select>
            </div>
            <label>Quantity
                <input name="quantity" inputmode="numeric" required>
            </label>
            <label>Unit price
                <input id="sale-unit-price" name="unit_price" type="number" min="0" step="0.01" inputmode="decimal" required>
            </label>
            <button type="submit">Add to cart</button>
        </form>
    </section>
    <section class="panel" data-cart data-subtotal="<?= Http::e((string) $totals['subtotal']) ?>" data-cart-lines="<?= Http::e((string) count($cart['lines'])) ?>">
        <h2>Cart</h2>
        <div class="table-wrap">
            <table>
                <caption>Items in this sale</caption>
                <thead><tr><th>Product</th><th>Qty</th><th>Price</th><th>Amount</th></tr></thead>
                <tbody>
                <?php foreach ($cart['lines'] as $index => $line): ?>
                    <tr>
                        <td><?= Http::e($line['product']) ?></td>
                        <td><?= Http::e((string) $line['quantity']) ?></td>
                        <td><?= Http::e(Http::money($line['unit_price'])) ?></td>
                        <td><?= Http::e(Http::money($line['quantity'] * $line['unit_price'])) ?></td>
                    </tr>
                <?php endforeach; ?>
                <?php if ($cart['lines'] === []): ?><tr><td colspan="4">Cart is empty.</td></tr><?php endif; ?>
                </tbody>
            </table>
        </div>
        <p>Subtotal <strong>Rs <span><?= Http::e(number_format((float) $totals['subtotal'], 2)) ?></span></strong></p>
        <p>Tax <strong>Rs <span data-tax-amount>0.00</span></strong></p>
        <p>Grand total <strong>Rs <span data-grand><?= Http::e(number_format((float) $totals['grand'], 2)) ?></span></strong></p>
        <form method="post" class="form-grid">
            <?= Http::csrfField() ?>
            <input type="hidden" name="action" value="remove">
            <label>Cart line
                <select name="line">
                    <?php foreach ($cart['lines'] as $index => $line): ?>
                        <option value="<?= Http::e((string) $index) ?>"><?= Http::e($line['product']) ?></option>
                    <?php endforeach; ?>
                </select>
            </label>
            <label>Quantity to remove
                <input name="quantity" inputmode="numeric" placeholder="Blank removes the line">
            </label>
            <button class="secondary" type="submit">Remove</button>
        </form>
        <form method="post" class="stack" id="complete-sale-form" style="margin-top:1rem">
            <?= Http::csrfField() ?>
            <input type="hidden" name="action" value="complete">
            <div class="form-grid">
                <label>Discount amount
                    <input name="discount" inputmode="decimal">
                </label>
                <label>Tax percent
                    <input name="tax" inputmode="decimal">
                </label>
            </div>
            <div class="form-grid">
                <label>Payment method
                    <select name="method" required>
                        <option value="">Select payment method...</option>
                        <?php foreach (Catalog::PAYMENT_METHODS as $method): ?>
                            <option value="<?= Http::e($method) ?>"><?= Http::e($method) ?></option>
                        <?php endforeach; ?>
                    </select>
                </label>
                <label>Amount received now (Rs)
                    <input name="amount_received" type="number" min="0" max="<?= Http::e((string) $totals['grand']) ?>" step="0.01" value="<?= Http::e(number_format((float) $totals['grand'], 2, '.', '')) ?>" required>
                </label>
            </div>
            <p class="note">Payment status is set automatically from the amount received and the remaining balance.</p>
        </form>
        <div class="actions sale-actions">
            <button type="submit" form="complete-sale-form">Complete sale</button>
            <form method="post">
                <?= Http::csrfField() ?>
                <input type="hidden" name="action" value="clear">
                <button class="secondary" type="submit">Clear</button>
            </form>
        </div>
    </section>
</div>
<dialog class="quick-add-dialog" data-quick-add-dialog aria-labelledby="quick-add-title">
    <div class="quick-add-heading">
        <h2 id="quick-add-title" data-quick-add-title></h2>
        <button class="secondary" type="button" data-close-quick-add aria-label="Close">Close</button>
    </div>
    <form class="stack" data-quick-add-form>
        <?= Http::csrfField() ?>
        <label>Name
            <input name="name" required maxlength="100" autocomplete="off">
        </label>
        <div data-quick-add-customer-fields hidden>
            <label>Phone
                <input name="phone" autocomplete="tel">
            </label>
            <label>Address
                <input name="address" autocomplete="street-address">
            </label>
        </div>
        <label data-quick-add-unit-field hidden>Unit
            <input name="unit" maxlength="30" placeholder="Piece, Sqft, etc.">
        </label>
        <label data-quick-add-price-field hidden>Unit price (Rs)
            <input name="unit_price" type="number" min="0" step="0.01" placeholder="0.00">
        </label>
        <p class="alert error" data-quick-add-error role="alert" hidden></p>
        <button type="submit" data-quick-add-submit>Add</button>
    </form>
</dialog>
<section class="panel" style="margin-top:1rem">
    <div class="table-wrap">
        <table>
            <caption>Latest completed sales</caption>
            <thead><tr><th>Invoice</th><th>Customer</th><th>Date</th><th>Total</th><th>Status</th></tr></thead>
            <tbody>
            <?php foreach ($completed as $row): ?>
                <tr>
                    <td><a href="<?= Http::e(Http::url('/sales/invoice?invoice=' . urlencode((string) $row['InvoiceNo']))) ?>"><?= Http::e($row['InvoiceNo']) ?></a></td>
                    <td><?= Http::e($row['CustomerName']) ?></td>
                    <td><?= Http::e($row['SaleDate']) ?></td>
                    <td><?= Http::e(Http::money($row['GrandTotal'])) ?></td>
                    <td><?= (int) $row['PaymentReconciliationRequired'] === 1 ? 'Reconciliation required' : Http::e($row['PaymentStatus']) ?></td>
                </tr>
            <?php endforeach; ?>
            <?php if ($completed === []): ?><tr><td colspan="5">No completed sales.</td></tr><?php endif; ?>
            </tbody>
        </table>
    </div>
</section>
