<?php use Fms\Http; ?>
<section class="cards">
    <article class="card"><span>Today's sales</span><strong><?= Http::e((string) $data['sales']) ?></strong></article>
    <article class="card"><span>Today's revenue</span><strong><?= Http::e(Http::money($data['revenue'])) ?></strong></article>
    <article class="card"><span>Orders today</span><strong><?= Http::e((string) $data['orders']) ?></strong></article>
    <article class="card"><span>Low stock rows</span><strong><?= Http::e((string) $data['low_stock']) ?></strong></article>
</section>
<p class="note">Low stock counts production rows whose quantity is 500 or less.</p>
<div class="grid-2" style="margin-bottom:1rem">
    <section class="panel">
        <h2>Revenue received — last 6 months</h2>
        <?php $maxRevenue = 1; foreach ($data['monthly_chart'] as $row) { $maxRevenue = max($maxRevenue, (float) $row['Revenue']); } ?>
        <div class="bars">
            <?php foreach ($data['monthly_chart'] as $row): ?>
                <div class="bar-row">
                    <span><?= Http::e($row['Label']) ?></span>
                    <div class="track" role="img" aria-label="<?= Http::e(Http::money($row['Revenue'])) ?>">
                        <span style="width: <?= Http::e((string) ((float) $row['Revenue'] / $maxRevenue * 100)) ?>%"></span>
                    </div>
                    <span><?= Http::e(Http::money($row['Revenue'])) ?></span>
                </div>
            <?php endforeach; ?>
        </div>
    </section>
    <section class="panel">
        <h2>Orders — last 6 months</h2>
        <?php $maxOrders = 1; foreach ($data['monthly_chart'] as $row) { $maxOrders = max($maxOrders, (int) $row['Orders']); } ?>
        <div class="bars">
            <?php foreach ($data['monthly_chart'] as $row): ?>
                <div class="bar-row">
                    <span><?= Http::e($row['Label']) ?></span>
                    <div class="track" role="img" aria-label="<?= Http::e((string) $row['Orders']) ?> orders">
                        <span style="width: <?= Http::e((string) ((int) $row['Orders'] / $maxOrders * 100)) ?>%"></span>
                    </div>
                    <span><?= Http::e((string) $row['Orders']) ?></span>
                </div>
            <?php endforeach; ?>
        </div>
    </section>
</div>
<section class="panel">
    <div class="table-wrap">
        <table>
            <caption>Recent sales</caption>
            <thead><tr><th>Invoice</th><th>Customer</th><th>Date</th><th>Grand total</th><th>Status</th></tr></thead>
            <tbody>
            <?php foreach ($data['recent'] as $row): ?>
                <tr>
                    <td><a href="<?= Http::e(Http::url('/sales/invoice?invoice=' . urlencode((string) $row['InvoiceNo']))) ?>"><?= Http::e($row['InvoiceNo']) ?></a></td>
                    <td><?= Http::e($row['CustomerName']) ?></td>
                    <td><?= Http::e($row['SaleDate']) ?></td>
                    <td><?= Http::e(Http::money($row['GrandTotal'])) ?></td>
                    <td><?= (int) $row['PaymentReconciliationRequired'] === 1 ? 'Reconciliation required' : Http::e($row['PaymentStatus']) ?></td>
                </tr>
            <?php endforeach; ?>
            <?php if ($data['recent'] === []): ?><tr><td colspan="5">No sales yet.</td></tr><?php endif; ?>
            </tbody>
        </table>
    </div>
</section>
