<?php

declare(strict_types=1);

use Spora\Plugins\Usage\Http\Exceptions\UsagePayloadException;
use Spora\Plugins\Usage\Http\UsagePayloadParser;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * The refusal a payload earns, as the two facts a caller reads.
 *
 * @param callable(): mixed $parse
 * @return array{status: int, code: string}
 */
function usageRefusal(callable $parse): array
{
    try {
        $parse();
    } catch (UsagePayloadException $e) {
        return [
            'status' => $e->status,
            'code' => $e->errorCode,
        ];
    }

    throw new RuntimeException('The payload was read instead of refused.');
}

it('reads a whole set of limits', function (): void {
    $parser = new UsagePayloadParser();

    $parsed = $parser->parseLimits(jsonRequest('PUT', '/api/v1/usage/principals/1/limits', [
        'limits' => [
            ['window' => 'day', 'unit' => 'credits', 'cap' => 100],
            ['window' => 'rolling', 'window_size' => 5, 'unit' => 'llm_calls', 'cap' => 50, 'mode' => 'soft', 'enabled' => false],
        ],
    ]));

    expect($parsed)->toBe([
        ['window' => 'day', 'window_size' => 1, 'unit' => 'credits', 'cap' => 100.0, 'mode' => 'hard', 'enabled' => true],
        ['window' => 'rolling', 'window_size' => 5, 'unit' => 'llm_calls', 'cap' => 50, 'mode' => 'soft', 'enabled' => false],
    ]);
});

it('refuses a limits payload that is not a list', function (): void {
    $parser = new UsagePayloadParser();

    $refusal = usageRefusal(fn() => $parser->parseLimits(jsonRequest('PUT', '/api/v1/usage/principals/1/limits', [
        'limits' => ['window' => 'day'],
    ])));

    expect($refusal)->toBe(['status' => 400, 'code' => 'BAD_REQUEST']);
});

it('refuses a limit that is not an object', function (): void {
    $parser = new UsagePayloadParser();

    $refusal = usageRefusal(fn() => $parser->parseLimits(jsonRequest('PUT', '/api/v1/usage/principals/1/limits', [
        'limits' => ['day'],
    ])));

    expect($refusal)->toBe(['status' => 400, 'code' => 'BAD_REQUEST']);
});

it('refuses a window the domain does not have', function (): void {
    $parser = new UsagePayloadParser();

    $refusal = usageRefusal(fn() => $parser->parseLimits(jsonRequest('PUT', '/api/v1/usage/principals/1/limits', [
        'limits' => [['window' => 'fortnight', 'unit' => 'credits', 'cap' => 10]],
    ])));

    expect($refusal)->toBe(['status' => 422, 'code' => 'INVALID_WINDOW']);
});

it('refuses a unit the domain does not have', function (): void {
    $parser = new UsagePayloadParser();

    $refusal = usageRefusal(fn() => $parser->parseLimits(jsonRequest('PUT', '/api/v1/usage/principals/1/limits', [
        'limits' => [['window' => 'day', 'unit' => 'widgets', 'cap' => 10]],
    ])));

    expect($refusal)->toBe(['status' => 422, 'code' => 'INVALID_UNIT']);
});

it('refuses a mode the domain does not have', function (): void {
    $parser = new UsagePayloadParser();

    $refusal = usageRefusal(fn() => $parser->parseLimits(jsonRequest('PUT', '/api/v1/usage/principals/1/limits', [
        'limits' => [['window' => 'day', 'unit' => 'credits', 'cap' => 10, 'mode' => 'fuzzy']],
    ])));

    expect($refusal)->toBe(['status' => 422, 'code' => 'INVALID_MODE']);
});

it('refuses two limits on the same window and unit', function (): void {
    $parser = new UsagePayloadParser();

    $refusal = usageRefusal(fn() => $parser->parseLimits(jsonRequest('PUT', '/api/v1/usage/principals/1/limits', [
        'limits' => [
            ['window' => 'day', 'unit' => 'credits', 'cap' => 10],
            ['window' => 'day', 'unit' => 'credits', 'cap' => 20],
        ],
    ])));

    expect($refusal)->toBe(['status' => 409, 'code' => 'CONFLICT']);
});

it('refuses a cap that is negative', function (): void {
    $parser = new UsagePayloadParser();

    $refusal = usageRefusal(fn() => $parser->parseLimits(jsonRequest('PUT', '/api/v1/usage/principals/1/limits', [
        'limits' => [['window' => 'day', 'unit' => 'credits', 'cap' => -1]],
    ])));

    expect($refusal)->toBe(['status' => 422, 'code' => 'INVALID_CAP']);
});

it('refuses a fractional cap on a counted unit', function (): void {
    // A credit cap is a decimal; a count cap is a whole number.
    $parser = new UsagePayloadParser();

    $refusal = usageRefusal(fn() => $parser->parseLimits(jsonRequest('PUT', '/api/v1/usage/principals/1/limits', [
        'limits' => [['window' => 'day', 'unit' => 'llm_calls', 'cap' => 1.5]],
    ])));

    expect($refusal)->toBe(['status' => 422, 'code' => 'INVALID_CAP']);
});

it('refuses an enabled flag that is not a boolean', function (): void {
    $parser = new UsagePayloadParser();

    $refusal = usageRefusal(fn() => $parser->parseLimits(jsonRequest('PUT', '/api/v1/usage/principals/1/limits', [
        'limits' => [['window' => 'day', 'unit' => 'credits', 'cap' => 10, 'enabled' => 'yes']],
    ])));

    expect($refusal)->toBe(['status' => 400, 'code' => 'BAD_REQUEST']);
});

it('refuses a rolling window without a window size', function (): void {
    $parser = new UsagePayloadParser();

    $refusal = usageRefusal(fn() => $parser->parseLimits(jsonRequest('PUT', '/api/v1/usage/principals/1/limits', [
        'limits' => [['window' => 'rolling', 'unit' => 'credits', 'cap' => 10]],
    ])));

    expect($refusal)->toBe(['status' => 422, 'code' => 'INVALID_WINDOW_SIZE']);
});

it('refuses a named window that claims a size of its own', function (): void {
    // The named windows are one hour wide by definition.
    $parser = new UsagePayloadParser();

    $refusal = usageRefusal(fn() => $parser->parseLimits(jsonRequest('PUT', '/api/v1/usage/principals/1/limits', [
        'limits' => [['window' => 'day', 'window_size' => 24, 'unit' => 'credits', 'cap' => 10]],
    ])));

    expect($refusal)->toBe(['status' => 422, 'code' => 'INVALID_WINDOW_SIZE']);
});

it('refuses a body that is not JSON', function (): void {
    $parser = new UsagePayloadParser();

    $request = Request::create(
        '/api/v1/usage/principals/1/limits',
        'PUT',
        [],
        [],
        [],
        ['CONTENT_TYPE' => 'application/json'],
        '{not json',
    );

    $refusal = usageRefusal(fn() => $parser->parseLimits($request));

    expect($refusal)->toBe(['status' => 400, 'code' => 'INVALID_JSON']);
});

it('reads a grant and trims its note', function (): void {
    $parser = new UsagePayloadParser();

    $parsed = $parser->parseGrant(jsonRequest('PUT', '/api/v1/usage/principals/1/credits', [
        'amount' => 250,
        'note' => '  Quarterly top-up  ',
    ]));

    expect($parsed)->toBe(['amount' => 250.0, 'note' => 'Quarterly top-up']);
});

it('refuses a grant of nothing', function (): void {
    $parser = new UsagePayloadParser();

    $refusal = usageRefusal(fn() => $parser->parseGrant(jsonRequest('PUT', '/api/v1/usage/principals/1/credits', ['amount' => 0])));

    expect($refusal)->toBe(['status' => 422, 'code' => 'INVALID_AMOUNT']);
});

it('refuses an amount that is not a number', function (): void {
    $parser = new UsagePayloadParser();

    $refusal = usageRefusal(fn() => $parser->parseGrant(jsonRequest('PUT', '/api/v1/usage/principals/1/credits', ['amount' => 'lots'])));

    expect($refusal)->toBe(['status' => 400, 'code' => 'BAD_REQUEST']);
});

it('refuses a note that is not a string', function (): void {
    $parser = new UsagePayloadParser();

    $refusal = usageRefusal(fn() => $parser->parseGrant(jsonRequest('PUT', '/api/v1/usage/principals/1/credits', [
        'amount' => 10,
        'note' => 42,
    ])));

    expect($refusal)->toBe(['status' => 400, 'code' => 'BAD_REQUEST']);
});

it('reads a price book', function (): void {
    $parser = new UsagePayloadParser();

    $parsed = $parser->parsePrices(jsonRequest('PUT', '/api/v1/usage/prices', [
        'prices' => [
            ['kind' => 'model', 'provider' => 'openai_compatible', 'key' => 'gpt-priced', 'input_price' => 0.5],
            ['kind' => 'tool', 'key' => 'Spora\\Tools\\EchoTool', 'call_price' => 2],
        ],
    ]));

    expect($parsed)->toBe([
        [
            'kind' => 'model',
            'provider' => 'openai_compatible',
            'key' => 'gpt-priced',
            'operation' => '',
            'input_price' => 0.5,
            'output_price' => 0.0,
            'cached_price' => 0.0,
            'call_price' => 0.0,
            'minute_price' => 0.0,
        ],
        [
            'kind' => 'tool',
            'provider' => '',
            'key' => 'Spora\\Tools\\EchoTool',
            'operation' => '',
            'input_price' => 0.0,
            'output_price' => 0.0,
            'cached_price' => 0.0,
            'call_price' => 2.0,
            'minute_price' => 0.0,
        ],
    ]);
});

it('keeps treating explicit null legacy model rates as zero', function (): void {
    $parsed = (new UsagePayloadParser())->parsePrices(jsonRequest('PUT', '/api/v1/usage/prices', [
        'prices' => [[
            'kind' => 'model', 'provider' => 'openai_compatible', 'key' => 'gpt-priced',
            'input_price' => null, 'output_price' => null, 'cached_price' => null, 'call_price' => null,
        ]],
    ]));

    expect($parsed[0])->toMatchArray([
        'input_price' => 0.0, 'output_price' => 0.0, 'cached_price' => 0.0, 'call_price' => 0.0,
    ]);
});

it('preserves irrelevant model and tool numeric rates from legacy price books', function (): void {
    $parsed = (new UsagePayloadParser())->parsePrices(jsonRequest('PUT', '/api/v1/usage/prices', [
        'prices' => [
            ['kind' => 'model', 'provider' => 'openai_compatible', 'key' => 'gpt-priced', 'call_price' => 3],
            ['kind' => 'tool', 'key' => 'Spora\\Tools\\EchoTool', 'input_price' => 2],
        ],
    ]));

    expect($parsed[0]['call_price'])->toBe(3.0)
        ->and($parsed[1]['input_price'])->toBe(2.0);
});

it('refuses a speech minute rate on a model or tool price', function (): void {
    $parser = new UsagePayloadParser();
    $model = usageRefusal(fn() => $parser->parsePrices(jsonRequest('PUT', '/api/v1/usage/prices', [
        'prices' => [['kind' => 'model', 'provider' => 'openai_compatible', 'key' => 'gpt-priced', 'minute_price' => 0.1]],
    ])));
    $tool = usageRefusal(fn() => $parser->parsePrices(jsonRequest('PUT', '/api/v1/usage/prices', [
        'prices' => [['kind' => 'tool', 'key' => 'Spora\\Tools\\EchoTool', 'minute_price' => 0.1]],
    ])));

    expect($model['status'])->toBe(422)->and($tool['status'])->toBe(422);
});

it('ignores speech rows before validating an unmarked legacy price replacement', function (): void {
    $parsed = (new UsagePayloadParser())->parsePriceReplacement(jsonRequest('PUT', '/api/v1/usage/prices', [
        'prices' => [
            ['kind' => 'speech', 'provider' => 'mistral', 'key' => 'voxtral-mini-latest', 'minute_price' => null],
            ['kind' => 'model', 'provider' => 'openai_compatible', 'key' => 'gpt-priced', 'input_price' => 0.5],
        ],
    ]));

    expect($parsed['replace_speech'])->toBeFalse()
        ->and(array_column($parsed['prices'], 'kind'))->toBe(['model']);
});


it('reads exact provider and model speech minute prices', function (): void {
    $parsed = (new UsagePayloadParser())->parsePrices(jsonRequest('PUT', '/api/v1/usage/prices', [
        'prices' => [['kind' => 'speech', 'provider' => 'openai_compatible', 'key' => 'whisper-1', 'minute_price' => 0.125]],
    ]));

    expect($parsed[0])->toBe([
        'kind' => 'speech', 'provider' => 'openai_compatible', 'key' => 'whisper-1', 'operation' => '',
        'input_price' => 0.0, 'output_price' => 0.0, 'cached_price' => 0.0, 'call_price' => 0.0, 'minute_price' => 0.125,
    ]);
});

it('distinguishes speech prices with delimiters in provider and model IDs', function (): void {
    $parser = new UsagePayloadParser();
    $prices = [
        ['kind' => 'speech', 'provider' => 'custom|regional', 'key' => 'transcribe', 'minute_price' => 0.125],
        ['kind' => 'speech', 'provider' => 'custom', 'key' => 'regional|transcribe', 'minute_price' => 0.25],
    ];
    $parsed = $parser->parsePrices(jsonRequest('PUT', '/api/v1/usage/prices', ['prices' => $prices]));
    expect(array_column($parsed, 'minute_price'))->toBe([0.125, 0.25]);

    $duplicate = usageRefusal(fn() => $parser->parsePrices(jsonRequest('PUT', '/api/v1/usage/prices', [
        'prices' => [$prices[0], $prices[0]],
    ])));
    expect($duplicate)->toBe(['status' => 409, 'code' => 'CONFLICT']);
});

it('refuses speech prices without a provider and irrelevant non-zero rates', function (): void {
    $parser = new UsagePayloadParser();
    $missingProvider = usageRefusal(fn() => $parser->parsePrices(jsonRequest('PUT', '/api/v1/usage/prices', [
        'prices' => [['kind' => 'speech', 'key' => 'whisper-1', 'minute_price' => 0.125]],
    ])));
    $foreignRate = usageRefusal(fn() => $parser->parsePrices(jsonRequest('PUT', '/api/v1/usage/prices', [
        'prices' => [['kind' => 'speech', 'provider' => 'openai_compatible', 'key' => 'whisper-1', 'call_price' => 1, 'minute_price' => 0.125]],
    ])));

    expect($missingProvider['status'])->toBe(422)->and($foreignRate['status'])->toBe(422);
});

it('requires an explicit finite speech minute rate and a boolean replacement marker', function (): void {
    $parser = new UsagePayloadParser();
    $missingRate = usageRefusal(fn() => $parser->parsePrices(jsonRequest('PUT', '/api/v1/usage/prices', [
        'prices' => [['kind' => 'speech', 'provider' => 'mistral', 'key' => 'voxtral-mini-latest']],
    ])));
    $badMarker = usageRefusal(fn() => $parser->parsePriceReplacement(jsonRequest('PUT', '/api/v1/usage/prices', [
        'replace_speech' => 'yes', 'prices' => [],
    ])));
    $overflow = usageRefusal(fn() => $parser->parsePrices(jsonRequest('PUT', '/api/v1/usage/prices', [
        'prices' => [['kind' => 'speech', 'provider' => 'mistral', 'key' => 'voxtral-mini-latest', 'minute_price' => 1e15]],
    ])));
    $nullRate = usageRefusal(fn() => $parser->parsePrices(jsonRequest('PUT', '/api/v1/usage/prices', [
        'prices' => [['kind' => 'speech', 'provider' => 'mistral', 'key' => 'voxtral-mini-latest', 'minute_price' => null]],
    ])));

    expect($missingRate['status'])->toBe(400)
        ->and($badMarker['status'])->toBe(400)
        ->and($nullRate['status'])->toBe(400)
        ->and($overflow['status'])->toBe(422);
});

it('refuses a price kind the domain does not have', function (): void {
    $parser = new UsagePayloadParser();

    $refusal = usageRefusal(fn() => $parser->parsePrices(jsonRequest('PUT', '/api/v1/usage/prices', [
        'prices' => [['kind' => 'subscription', 'key' => 'gpt-priced']],
    ])));

    expect($refusal)->toBe(['status' => 422, 'code' => 'INVALID_KIND']);
});

it('refuses a price without a key', function (): void {
    $parser = new UsagePayloadParser();

    $refusal = usageRefusal(fn() => $parser->parsePrices(jsonRequest('PUT', '/api/v1/usage/prices', [
        'prices' => [['kind' => 'model', 'provider' => 'openai_compatible', 'key' => '  ']],
    ])));

    expect($refusal)->toBe(['status' => 422, 'code' => 'INVALID_KEY']);
});

it('keeps missing and non-string price keys as bad requests', function (): void {
    $parser = new UsagePayloadParser();
    foreach ([[], ['key' => null], ['key' => 12]] as $keyFields) {
        $refusal = usageRefusal(fn() => $parser->parsePrices(jsonRequest('PUT', '/api/v1/usage/prices', [
            'prices' => [array_merge(['kind' => 'model'], $keyFields)],
        ])));

        expect($refusal)->toBe(['status' => 400, 'code' => 'BAD_REQUEST']);
    }
});

it('refuses a tool price that names a provider', function (): void {
    // A row that carries the other half would sit in the price book and
    // never match a lookup.
    $parser = new UsagePayloadParser();

    $refusal = usageRefusal(fn() => $parser->parsePrices(jsonRequest('PUT', '/api/v1/usage/prices', [
        'prices' => [['kind' => 'tool', 'provider' => 'openai_compatible', 'key' => 'gpt-priced']],
    ])));

    expect($refusal)->toBe(['status' => 422, 'code' => 'INVALID_PROVIDER']);
});

it('refuses a model price that names an operation', function (): void {
    $parser = new UsagePayloadParser();

    $refusal = usageRefusal(fn() => $parser->parsePrices(jsonRequest('PUT', '/api/v1/usage/prices', [
        'prices' => [['kind' => 'model', 'provider' => 'openai_compatible', 'key' => 'gpt-priced', 'operation' => 'chat']],
    ])));

    expect($refusal)->toBe(['status' => 422, 'code' => 'INVALID_OPERATION']);
});

it('refuses a price that is negative', function (): void {
    $parser = new UsagePayloadParser();

    $refusal = usageRefusal(fn() => $parser->parsePrices(jsonRequest('PUT', '/api/v1/usage/prices', [
        'prices' => [['kind' => 'model', 'provider' => 'openai_compatible', 'key' => 'gpt-priced', 'input_price' => -1]],
    ])));

    expect($refusal)->toBe(['status' => 422, 'code' => 'INVALID_PRICE']);
});

it('refuses two prices on the same key', function (): void {
    $parser = new UsagePayloadParser();

    $refusal = usageRefusal(fn() => $parser->parsePrices(jsonRequest('PUT', '/api/v1/usage/prices', [
        'prices' => [
            ['kind' => 'model', 'provider' => 'openai_compatible', 'key' => 'gpt-priced'],
            ['kind' => 'model', 'provider' => 'openai_compatible', 'key' => 'gpt-priced'],
        ],
    ])));

    expect($refusal)->toBe(['status' => 409, 'code' => 'CONFLICT']);
});

it('refuses a price book that is not a list', function (): void {
    $parser = new UsagePayloadParser();

    $refusal = usageRefusal(fn() => $parser->parsePrices(jsonRequest('PUT', '/api/v1/usage/prices', ['prices' => 'none'])));

    expect($refusal)->toBe(['status' => 400, 'code' => 'BAD_REQUEST']);
});

it('answers a malformed body with the status the API promises', function (): void {
    // A malformed value is a 400 and a value the server reads but will not
    // store is a 422.
    $parser = new UsagePayloadParser();

    $malformed = usageRefusal(fn() => $parser->parsePrices(jsonRequest('PUT', '/api/v1/usage/prices', ['prices' => 42])));
    $unreadable = usageRefusal(fn() => $parser->parsePrices(jsonRequest('PUT', '/api/v1/usage/prices', [
        'prices' => [['kind' => 'model', 'provider' => 'openai_compatible', 'key' => 'gpt-priced', 'input_price' => -1]],
    ])));

    expect($malformed['status'])->toBe(Response::HTTP_BAD_REQUEST)
        ->and($unreadable['status'])->toBe(Response::HTTP_UNPROCESSABLE_ENTITY);
});
