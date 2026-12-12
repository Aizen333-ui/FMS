(function () {
    document.querySelectorAll("[data-auto-dismiss]").forEach(function (alert) {
        window.setTimeout(function () {
            alert.remove();
        }, 10000);
    });

    document.querySelectorAll("[data-toggle-radio]").forEach(function (radio) {
        let wasCheckedOnPointerDown = false;

        radio.addEventListener("pointerdown", function () {
            wasCheckedOnPointerDown = radio.checked;
        });

        radio.addEventListener("click", function () {
            if (wasCheckedOnPointerDown && radio.checked) {
                radio.checked = false;
                radio.dispatchEvent(new Event("change", { bubbles: true }));
            }
            wasCheckedOnPointerDown = false;
        });
    });

    const toggle = document.querySelector("[data-menu]");
    const sidebar = document.querySelector(".sidebar");
    if (toggle && sidebar) {
        toggle.addEventListener("click", function () {
            const open = sidebar.classList.toggle("open");
            toggle.setAttribute("aria-expanded", open ? "true" : "false");
        });
    }

    const formFields = function (form) {
        return Array.from(form.querySelectorAll("input, select, textarea")).filter(function (field) {
            return !field.disabled
                && !field.readOnly
                && field.getClientRects().length > 0
                && !["hidden", "button", "submit", "reset", "image"].includes(field.type);
        });
    };

    document.querySelectorAll("form").forEach(function (form) {
        form.addEventListener("keydown", function (event) {
            if (event.key !== "Enter" || event.isComposing || event.shiftKey
                || event.altKey || event.ctrlKey || event.metaKey
                || event.target.matches("textarea, button, input[type=button], input[type=submit], input[type=reset]")) {
                return;
            }
            const fields = formFields(form);
            const nextIndex = fields.indexOf(event.target) + 1;
            if (nextIndex > 0 && nextIndex < fields.length) {
                event.preventDefault();
                fields[nextIndex].focus();
            }
        });
    });

    if (document.activeElement === document.body) {
        const firstForm = Array.from(document.querySelectorAll("form"))
            .map(function (form) {
                return formFields(form);
            })
            .find(function (fields) {
                return fields.length > 0;
            });
        if (firstForm) firstForm[0].focus();
    }

    const quickAddDialog = document.querySelector("[data-quick-add-dialog]");
    const quickAddForm = quickAddDialog && quickAddDialog.querySelector("[data-quick-add-form]");
    if (quickAddDialog && quickAddForm) {
        const title = quickAddDialog.querySelector("[data-quick-add-title]");
        const error = quickAddDialog.querySelector("[data-quick-add-error]");
        const submit = quickAddDialog.querySelector("[data-quick-add-submit]");
        const customerFields = quickAddDialog.querySelector("[data-quick-add-customer-fields]");
        const unitField = quickAddDialog.querySelector("[data-quick-add-unit-field]");
        const priceField = quickAddDialog.querySelector("[data-quick-add-price-field]");
        let currentType = "";

        document.querySelectorAll("[data-open-quick-add]").forEach(function (button) {
            button.addEventListener("click", function () {
                currentType = button.getAttribute("data-open-quick-add");
                const isCustomer = currentType === "customer";
                title.textContent = isCustomer ? "Add customer" : "Add product";
                customerFields.hidden = !isCustomer;
                unitField.hidden = isCustomer;
                priceField.hidden = isCustomer;
                quickAddForm.elements.unit.required = !isCustomer;
                quickAddForm.elements.unit_price.required = !isCustomer;
                quickAddForm.action = isCustomer ? button.dataset.customerEndpoint : button.dataset.productEndpoint;
                quickAddForm.reset();
                error.hidden = true;
                error.textContent = "";
                submit.textContent = isCustomer ? "Add customer" : "Add product";
                quickAddDialog.showModal();
                quickAddForm.elements.name.focus();
            });
        });

        quickAddDialog.querySelector("[data-close-quick-add]").addEventListener("click", function () {
            quickAddDialog.close();
        });

        quickAddForm.addEventListener("submit", async function (event) {
            event.preventDefault();
            error.hidden = true;
            submit.disabled = true;
            try {
                const response = await fetch(quickAddForm.action, {
                    method: "POST",
                    body: new FormData(quickAddForm),
                    headers: { Accept: "application/json" }
                });
                const result = await response.json();
                if (!response.ok) {
                    throw new Error(result.error || "Unable to add this entry.");
                }

                const item = result.item;
                const select = document.querySelector(currentType === "customer"
                    ? '[name="customer_id"]'
                    : '[name="product"]');
                const option = document.createElement("option");
                option.value = currentType === "customer" ? item.id : item.name;
                option.textContent = currentType === "customer"
                    ? item.name
                    : item.name + " (" + item.unit + ")";
                if (currentType === "product") {
                    option.dataset.unitPrice = item.unit_price;
                }
                select.append(option);
                const saleCart = document.querySelector("[data-cart]");
                const cartLines = Number(saleCart ? saleCart.dataset.cartLines : "0");
                if (currentType !== "customer" || cartLines === 0) {
                    select.value = option.value;
                }
                if (currentType === "product") {
                    document.querySelector("#sale-unit-price").value = item.unit_price;
                }
                quickAddDialog.close();
            } catch (requestError) {
                error.textContent = requestError.message || "Unable to add this entry.";
                error.hidden = false;
            } finally {
                submit.disabled = false;
            }
        });
    }

    const saleProduct = document.querySelector("#sale-product");
    const saleUnitPrice = document.querySelector("#sale-unit-price");
    if (saleProduct && saleUnitPrice) {
        saleProduct.addEventListener("change", function () {
            const option = saleProduct.selectedOptions[0];
            saleUnitPrice.value = option && option.dataset.unitPrice ? option.dataset.unitPrice : "";
        });
    }

    const cart = document.querySelector("[data-cart]");
    if (cart) {
        const discount = cart.querySelector("[name=discount]");
        const tax = cart.querySelector("[name=tax]");
        const amountReceived = cart.querySelector("[name=amount_received]");
        const subtotal = Number(cart.getAttribute("data-subtotal") || "0");
        const grand = cart.querySelector("[data-grand]");
        const taxOut = cart.querySelector("[data-tax-amount]");
        let amountReceivedEdited = false;
        const refresh = function () {
            const discountValue = Number(discount && discount.value ? discount.value : "0");
            const taxPercent = Number(tax && tax.value ? tax.value : "0");
            const taxAmount = subtotal * (Number.isFinite(taxPercent) ? taxPercent : 0) / 100;
            const total = subtotal - (Number.isFinite(discountValue) ? discountValue : 0) + taxAmount;
            if (taxOut) taxOut.textContent = taxAmount.toFixed(2);
            if (grand) grand.textContent = total.toFixed(2);
            if (amountReceived) {
                const payable = Math.max(0, total);
                amountReceived.max = payable.toFixed(2);
                if (!amountReceivedEdited) amountReceived.value = payable.toFixed(2);
            }
        };
        discount && discount.addEventListener("input", refresh);
        tax && tax.addEventListener("input", refresh);
        amountReceived && amountReceived.addEventListener("input", function () {
            amountReceivedEdited = true;
        });
    }

    const reason = document.querySelector("[data-reason]");
    const worker = document.querySelector("[data-worker]");
    if (reason && worker) {
        const sync = function () {
            worker.hidden = reason.value !== "Worker Salary";
        };
        reason.addEventListener("change", sync);
        sync();
    }

})();
