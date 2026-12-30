{{--
    The free sentence at the top of a printed receipt («بدل تبرع» until it is
    changed). It is typed on screen, never printed as a form, and remembered on
    the device; the point of sale edits the same remembered sentence.
    With $auto the receipt prints as soon as it opens.
--}}
<style>
    .receipt-heading {
        font-size: 15px;
        font-weight: 700;
        margin: 4px 0;
        overflow-wrap: anywhere;
    }

    .receipt-heading:empty {
        display: none;
    }

    .receipt-toolbar {
        margin-bottom: 12px;
        padding: 10px;
        border: 1px solid #ccc;
        border-radius: 8px;
        background: #f6f6f6;
        text-align: right;
    }

    .receipt-toolbar label {
        display: block;
        font-weight: 700;
        margin-bottom: 4px;
    }

    .receipt-toolbar input {
        width: 100%;
        padding: 7px 8px;
        border: 1px solid #999;
        border-radius: 6px;
        font: inherit;
        font-size: 14px;
    }

    .receipt-toolbar p {
        margin: 4px 0 8px;
        font-size: 11px;
        color: #555;
    }

    .receipt-toolbar button {
        width: 100%;
        padding: 9px;
        border: 0;
        border-radius: 6px;
        background: #023D55;
        color: #fff;
        font: inherit;
        font-size: 14px;
        font-weight: 700;
        cursor: pointer;
    }

    @media print {
        .receipt-toolbar {
            display: none;
        }
    }
</style>

<form class="receipt-toolbar" id="receipt-toolbar">
    <label for="receipt-heading-input">{{ __('invoices.print.heading') }}</label>
    <input id="receipt-heading-input" type="text" maxlength="120" autocomplete="off" placeholder="{{ __('invoices.print.heading_placeholder') }}">
    <p>{{ __('invoices.print.heading_hint') }}</p>
    <button type="submit">{{ __('invoices.actions.print') }}</button>
</form>

<div class="receipt-heading" id="receipt-heading"></div>

<script>
    (() => {
        const key = @js(\App\Support\ReceiptHeading::STORAGE_KEY);
        const input = document.getElementById('receipt-heading-input');
        const heading = document.getElementById('receipt-heading');
        let saved = null;

        // Storage can be blocked; the receipt still prints with the default.
        try {
            saved = localStorage.getItem(key);
        } catch (e) {}

        input.value = saved ?? @js(__('invoices.print.heading_default'));
        heading.textContent = input.value.trim();

        input.addEventListener('input', () => {
            heading.textContent = input.value.trim();

            try {
                localStorage.setItem(key, input.value.trim());
            } catch (e) {}
        });

        document.getElementById('receipt-toolbar').addEventListener('submit', (event) => {
            event.preventDefault();
            window.print();
        });

        @if ($auto)
            window.addEventListener('load', () => window.print());
        @endif
    })();
</script>
