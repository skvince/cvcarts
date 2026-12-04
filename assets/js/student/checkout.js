(function () {
    var initializedPaymentMethods = new WeakSet();

    function initializeCheckoutPayment() {
        var paymentMethod = document.getElementById('payment-method');
        var paymentReference = document.getElementById('transaction-reference');
        var paymentProof = document.getElementById('payment-proof');
        var onlinePaymentFields = document.getElementById('online-payment-fields');

        if (!paymentMethod || initializedPaymentMethods.has(paymentMethod)) {
            return;
        }
        initializedPaymentMethods.add(paymentMethod);

        function updatePaymentRequirements() {
            var selectedOption = paymentMethod.options[paymentMethod.selectedIndex];
            var online = !!selectedOption && selectedOption.dataset.paymentType === 'online';
            var selectedMethod = paymentMethod.value;

            if (paymentReference) {
                paymentReference.required = online;
                paymentReference.disabled = !online;
                if (!online) {
                    paymentReference.value = '';
                }
            }
            if (paymentProof) {
                paymentProof.required = online;
                paymentProof.disabled = !online;
                if (!online) {
                    paymentProof.value = '';
                    paymentProof.dispatchEvent(new Event('change', { bubbles: true }));
                }
            }
            if (onlinePaymentFields) {
                onlinePaymentFields.hidden = !online;
            }

            document.querySelectorAll('[data-payment-panel]').forEach(function (panel) {
                panel.hidden = panel.dataset.paymentPanel !== selectedMethod;
            });
            document.querySelectorAll('[data-payment-status]').forEach(function (panel) {
                panel.hidden = panel.dataset.paymentStatus !== selectedMethod;
            });
        }

        paymentMethod.addEventListener('input', updatePaymentRequirements, true);
        paymentMethod.addEventListener('change', updatePaymentRequirements, true);
        updatePaymentRequirements();
    }

    if (document.readyState === 'loading') {
        document.addEventListener('DOMContentLoaded', initializeCheckoutPayment, { once: true });
    } else {
        initializeCheckoutPayment();
    }
    document.addEventListener('cvcarts:content-updated', initializeCheckoutPayment);
}());
