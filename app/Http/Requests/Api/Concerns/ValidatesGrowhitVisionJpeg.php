<?php

namespace App\Http\Requests\Api\Concerns;

use Closure;
use Illuminate\Contracts\Validation\ValidationRule;

trait ValidatesGrowhitVisionJpeg
{
    private const MAX_IMAGE_BYTES = 280000;

    /**
     * @return array<string, ValidationRule|array<mixed>|string>
     */
    protected function visionJpegRules(): array
    {
        return [
            'image' => ['sometimes', 'nullable', 'string', 'max:400000', $this->validateJpeg(...)],
        ];
    }

    public function jpeg(): ?string
    {
        $image = $this->validated('image');

        return is_string($image) && $image !== '' ? $image : null;
    }

    /** @return array<string, string> */
    protected function visionJpegMessages(): array
    {
        return [
            'image.string' => 'La cámara tiene que enviar un fotograma JPEG.',
        ];
    }

    protected function prepareJpegForValidation(): void
    {
        $image = $this->filled('image') ? trim((string) $this->input('image')) : null;
        if ($this->dropInvalidVisionJpeg() && $image !== null && ! $this->usableJpeg($image))
        {
            $image = null;
        }
        $this->merge([
            'image' => $image,
        ]);
    }

    protected function dropInvalidVisionJpeg(): bool
    {
        return false;
    }

    private function usableJpeg(?string $image): bool
    {
        if ($image === null || $image === '')
        {
            return false;
        }

        $jpeg = base64_decode($image, true);

        return $jpeg !== false && base64_encode($jpeg) === $image && strlen($jpeg) >= 24
            && strlen($jpeg) <= self::MAX_IMAGE_BYTES && str_starts_with($jpeg, "\xFF\xD8\xFF");
    }

    private function validateJpeg(string $attribute, mixed $image, Closure $fail): void
    {
        if ($image === null || $image === '')
        {
            return;
        }
        if (! is_string($image))
        {
            $fail('La cámara tiene que enviar un fotograma JPEG.');

            return;
        }
        $jpeg = base64_decode($image, true);
        if ($jpeg === false || base64_encode($jpeg) !== $image || strlen($jpeg) < 24
            || strlen($jpeg) > self::MAX_IMAGE_BYTES || ! str_starts_with($jpeg, "\xFF\xD8\xFF"))
        {
            $fail('Enviá un fotograma JPEG de la cámara, de hasta 280 KB.');
        }
    }
}
