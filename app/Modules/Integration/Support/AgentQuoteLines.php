<?php

namespace App\Modules\Integration\Support;

use App\Modules\Sales\Actions\SalesWorkflow;
use App\Modules\Sales\Models\SalesQuoteLine;
use App\Modules\Sales\Support\SalesQuotePresentation;
use Illuminate\Http\Request;
use Illuminate\Support\Arr;
use Symfony\Component\HttpFoundation\InputBag;

final class AgentQuoteLines
{
    private const ACTIONS = [
        'nexum.quotes.add_line' => 'addQuoteLine',
        'nexum.quotes.update_line' => 'updateQuoteLine',
        'nexum.quotes.delete_line' => 'deleteQuoteLine',
    ];

    public static function commands(): array
    {
        $target = ['opportunity_id' => 'id', 'version_id' => 'id', 'expected_revision' => 'revision'];
        $line = ['line_id' => 'id'];
        $fields = [
            'section' => 'quote_line_slot', 'downstream_type' => 'quote_line_slot',
            'name' => 'site_text', 'description' => 'sales_note?',
            'quantity' => 'quote_quantity', 'unit_price_ex_vat' => 'quote_amount',
            'unit_cost_ex_vat' => 'quote_amount?', 'discount_value' => 'quote_amount?',
            'discount_type' => 'quote_discount_type', 'vat_rate' => 'quote_vat?', 'billing_cadence' => 'quote_cadence?',
        ];
        $base = ['permission' => 'sales.quote_manage', 'pack' => 'sales'];

        return [
            'nexum.quotes.add_line' => $base + [
                'description' => 'Add a manually priced line to the current editable quote draft. Supply the revision from quotes.version.',
                'fields' => $target + $fields,
            ],
            'nexum.quotes.update_line' => $base + [
                'description' => 'Update a line in the current editable quote draft. Read the current fields and revision from quotes.version first.',
                'fields' => $target + $line + $fields,
            ],
            'nexum.quotes.delete_line' => $base + [
                'description' => 'Remove the specified line from the current editable quote draft. Supply the revision from quotes.version.',
                'fields' => $target + $line,
            ],
        ];
    }

    public static function execute(string $name, array $args, Request $request): SalesQuoteLine
    {
        [$opportunity, $version] = AgentSalesQuotes::lockTarget($args);
        abort_unless($version?->isEditable(), 422);

        $line = isset($args['line_id']) ? $version->lines()->lockForUpdate()->findOrFail($args['line_id']) : null;
        $payload = Arr::except($args, ['client_id', 'opportunity_id', 'version_id', 'expected_revision', 'line_id']);
        if ($name === 'nexum.quotes.add_line') {
            $payload['source_type'] = 'custom';
        } elseif ($name === 'nexum.quotes.update_line' && isset(SalesQuotePresentation::CADENCES[$line?->billing_cadence])) {
            $payload += ['billing_cadence' => $line->billing_cadence];
        }
        $sub = clone $request;
        $sub->query = new InputBag();
        $sub->setJson(new InputBag($payload));
        $parameters = ['request' => $sub, 'sale' => $opportunity] + ($line === null ? [] : ['line' => $line]);

        $result = app()->call([app(SalesWorkflow::class), self::ACTIONS[$name]], $parameters);
        abort_unless($result->level === 'success', 422);

        return $line ?? $version->lines()->findOrFail($result->data['line_id']);
    }
}
