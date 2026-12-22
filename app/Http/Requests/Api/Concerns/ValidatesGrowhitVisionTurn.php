<?php

namespace App\Http\Requests\Api\Concerns;

use Closure;
use Illuminate\Contracts\Validation\ValidationRule;

trait ValidatesGrowhitVisionTurn
{
    private const PCM_BYTES_PER_SECOND = 32000;

    private const MAX_IMAGE_BYTES = 280000;

    private int $audioSeconds = 0;

    /**
     * @return array<string, ValidationRule|array<mixed>|string>
     */
    protected function visionTurnRules(): array
    {
        return [
            'confirmed' => ['accepted'],
            'language' => ['required', 'string', 'in:es'],
            'audio' => ['bail', 'required', 'string', 'max:640000', $this->validateAudio(...)],
            'image' => ['sometimes', 'nullable', 'string', 'max:400000', $this->validateImage(...)],
            'history' => ['sometimes', 'array', 'max:8'],
            'history.*.role' => ['required', 'string', 'in:user,agent'],
            'history.*.text' => ['required', 'string', 'max:500'],
        ];
    }

    public function audioSeconds(): int
    {
        return $this->audioSeconds;
    }

    public function jpeg(): ?string
    {
        $image = $this->validated('image');

        return is_string($image) && $image !== '' ? $image : null;
    }

    /** @return list<array{role: string, text: string}> */
    public function history(): array
    {
        $history = $this->validated('history') ?? [];

        return is_array($history) ? array_values($history) : [];
    }

    /** @return array<string, string> */
    protected function visionTurnMessages(): array
    {
        return [
            'confirmed.accepted' => 'Confirmá que querés hablar con el agente.',
            'language.in' => 'Solo se admite audio en español.',
            'audio.required' => 'Enviá el audio de una intervención.',
            'image.string' => 'La cámara tiene que enviar un fotograma JPEG.',
        ];
    }

    private function validateAudio(string $attribute, string $audio, Closure $fail): void
    {
        $pcm = base64_decode($audio, true);
        $bytes = $pcm === false ? 0 : strlen($pcm);
        if ($bytes < self::PCM_BYTES_PER_SECOND / 2 || $bytes > self::PCM_BYTES_PER_SECOND * 15
            || $bytes % 2 !== 0 || base64_encode($pcm) !== $audio)
        {
            $fail('Enviá entre 0,5 y 15 segundos de audio PCM mono de 16 bits a 16 kHz en base64.');

            return;
        }

        $this->audioSeconds = (int) ceil($bytes / self::PCM_BYTES_PER_SECOND);
    }

    private function validateImage(string $attribute, mixed $image, Closure $fail): void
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
