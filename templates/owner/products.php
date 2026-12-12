<?php use Fms\Http; ?>
<section class="panel">
    <h2>Products</h2>
    <form method="post" class="stack" id="product-form">
        <?= Http::csrfField() ?>
        <div class="form-grid">
            <label>Name
                <input name="name" required maxlength="100" value="<?= Http::e(Http::old('name')) ?>">
            </label>
            <label>Unit
                <input name="unit" required maxlength="30" value="<?= Http::e(Http::old('unit')) ?>" placeholder="Piece, Sqft, …">
            </label>
            <label>Unit price (Rs)
                <input name="unit_price" type="number" min="0" step="0.01" required value="<?= Http::e(Http::old('unit_price')) ?>">
            </label>
        </div>
        <div class="actions product-actions">
            <button type="submit" name="action" value="add">Add product</button>
            <button class="secondary" type="submit" name="action" value="update_price">Update selected price</button>
            <button class="danger" type="submit" name="action" value="delete" formnovalidate>Remove product</button>
        </div>
        <div class="table-wrap">
            <table>
                <caption>Products</caption>
                <thead><tr><th>Select</th><th>ID</th><th>Name</th><th>Unit</th><th>Unit price</th></tr></thead>
                <tbody>
                <?php foreach ($rows as $row): ?>
                    <tr>
                        <td><input type="radio" name="product_id" data-toggle-radio data-product='<?= Http::e(json_encode($row, JSON_HEX_APOS | JSON_HEX_QUOT)) ?>' value="<?= Http::e($row['ProductID']) ?>" aria-label="Select <?= Http::e($row['Name']) ?>"></td>
                        <td><?= Http::e($row['ProductID']) ?></td>
                        <td><?= Http::e($row['Name']) ?></td>
                        <td><?= Http::e($row['Unit']) ?></td>
                        <td><?= $row['UnitPrice'] === null ? 'Unpriced' : Http::e(Http::money($row['UnitPrice'])) ?></td>
                    </tr>
                <?php endforeach; ?>
                <?php if ($rows === []): ?><tr><td colspan="5">No products yet.</td></tr><?php endif; ?>
                </tbody>
            </table>
        </div>
    </form>
    <p class="note">Products with production records cannot be removed.</p>
</section>
<script>
document.getElementById("product-form").addEventListener("submit", function (event) {
    const form = event.currentTarget;
    const selectedProduct = form.querySelector("[name=product_id]:checked");
    if (event.submitter && event.submitter.value === "delete" && selectedProduct
        && !window.confirm("Are you sure you want to remove the selected product?")) {
        event.preventDefault();
    }
});
document.querySelectorAll("[data-product]").forEach(function (radio) {
    radio.addEventListener("change", function () {
        const selected = document.querySelector("[name=product_id]:checked");
        if (!selected) return;
        const product = JSON.parse(selected.getAttribute("data-product"));
        const form = document.getElementById("product-form");
        form.elements.name.value = product.Name;
        form.elements.unit.value = product.Unit;
        form.elements.unit_price.value = product.UnitPrice ?? "";
    });
});
</script>
<p class="page-back"><a class="button secondary" href="<?= Http::e(Http::url('/owner')) ?>">Back</a></p>
