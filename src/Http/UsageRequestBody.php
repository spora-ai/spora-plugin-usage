<?php

declare(strict_types=1);

namespace Spora\Plugins\Usage\Http;

use JsonException;
use Spora\Http\JsonControllerHelpers;
use Spora\Plugins\Usage\Http\Exceptions\UsagePayloadException;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;

/** Decodes the JSON object shared by usage admin payload parsers. */
final class UsageRequestBody
{
    use JsonControllerHelpers;

    /** @return array<string, mixed> */
    public function read(Request $request): array
    {
        try {
            return $this->decodeJson($request);
        } catch (JsonException) {
            throw new UsagePayloadException('INVALID_JSON', 'Request body must be valid JSON.', Response::HTTP_BAD_REQUEST);
        }
    }
}
