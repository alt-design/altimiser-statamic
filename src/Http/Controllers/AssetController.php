<?php

namespace AltDesign\Altimiser\Http\Controllers;

use AltDesign\Altimiser\Assets\ImageAssets;
use Closure;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * An image from Altimiser, saved into the asset library.
 *
 * Its own endpoint because the file travels in the request, which no change on
 * the changes endpoint ever carries.
 */
class AssetController
{
    private int $maximumEncodedLength = 14000000;

    private int $maximumBytes = 10 * 1024 * 1024;

    public function __invoke(Request $request, ImageAssets $images): JsonResponse
    {
        $validated = $request->validate([
            'reference' => ['required', 'string', 'max:64'],
            'filename' => ['required', 'string', 'max:150', 'regex:/^[a-z0-9]+(?:-[a-z0-9]+)*\.(?:jpg|png|webp)\z/'],
            'mime_type' => ['required', 'string', 'in:image/jpeg,image/png,image/webp'],
            'data' => ['required', 'string', $this->strictBase64WithinLimit()],
            'alt' => ['required', 'string', 'max:1000'],
        ]);

        return response()->json($images->store($validated));
    }

    private function strictBase64WithinLimit(): Closure
    {
        return function (string $attribute, mixed $value, Closure $fail): void {
            if (is_string($value) && strlen($value) > $this->maximumEncodedLength) {
                $fail('The data must be no larger than 10 MB once decoded.');

                return;
            }

            $decoded = is_string($value) ? base64_decode($value, true) : false;

            if ($decoded === false) {
                $fail('The data must be base64 encoded.');

                return;
            }

            if (strlen($decoded) > $this->maximumBytes) {
                $fail('The data must be no larger than 10 MB once decoded.');
            }
        };
    }
}
