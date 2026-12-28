function caioShowToast(message, isError) {
    isError = isError || false;
    var existingToast = document.getElementById("caio-toast-notification");
    if (existingToast) {
        existingToast.remove();
    }
    var toast = document.createElement('div');
    toast.id = 'caio-toast-notification';
    toast.className = 'caio-toast show' + (isError ? ' error' : '');
    toast.textContent = message;
    document.body.appendChild(toast);
    setTimeout(function() {
        if (toast) {
            toast.className = toast.className.replace('show', '');
            setTimeout(function() {
                if (toast && toast.parentNode) {
                    toast.parentNode.removeChild(toast);
                }
            }, 500);
        }
    }, 3000);
}

jQuery(document).ready(function($) {

    // Custom stepper buttons (supports click, Shift+click, and press-and-hold)
    let stepperHoldTimeout  = null;
    let stepperHoldInterval = null;

    function clearStepperHold() {
        clearTimeout(stepperHoldTimeout);
        clearInterval(stepperHoldInterval);
        stepperHoldTimeout  = null;
        stepperHoldInterval = null;
    }

    function stepNumberInput($input, direction, shiftKey) {
        const minAttr    = parseInt($input.attr('min'), 10);
        const maxAttr    = parseInt($input.attr('max'), 10);
        const stepAttr   = parseInt($input.attr('step'), 10);
        const minVal     = isNaN(minAttr) ? 0 : minAttr;
        const maxVal     = isNaN(maxAttr) ? Infinity : maxAttr;
        const normalStep = (!isNaN(stepAttr) && stepAttr > 0) ? stepAttr : 1;
        const current    = parseInt($input.val(), 10);
        const base       = isNaN(current) ? minVal : current;
        const shiftStep  = parseInt($input.data('shift-step'), 10) || 100;
        const delta      = (shiftKey ? shiftStep : normalStep) * direction;
        const next       = Math.min(maxVal, Math.max(minVal, base + delta));
        $input.val(next);
    }

    $(document).on('mouseup blur', clearStepperHold);

    $('.caio-number-stepper').on('mouseleave', '.caio-step-btn', clearStepperHold);

    $('.caio-number-stepper').on('mousedown', '.caio-step-btn', function(e) {
        if (e.button !== 0) return;
        e.preventDefault();
        const $input    = $(this).closest('.caio-number-stepper').find('input[type="number"]');
        const direction = $(this).hasClass('caio-step-up') ? 1 : -1;
        const useShift  = e.shiftKey;

        stepNumberInput($input, direction, useShift);
        clearStepperHold();

        stepperHoldTimeout = setTimeout(function() {
            stepperHoldInterval = setInterval(function() {
                stepNumberInput($input, direction, useShift);
            }, 65);
        }, 350);
    });
    // End - Custom stepper buttons

});