<?php

namespace App\Services\Contacts;

use App\Models\Contact;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Storage;

class ContactPhotoStore
{
    private const DISK = 'public';

    private const MAX_IMAGE_BYTES = 280000;

    public function relativePath(int $teamId, int $contactId): string
    {
        return 'contacts/photos/'.$teamId.'/'.$contactId.'.jpg';
    }

    public function exists(int $teamId, int $contactId): bool
    {
        if ($teamId < 1 || $contactId < 1)
        {
            return false;
        }

        return Storage::disk(self::DISK)->exists($this->relativePath($teamId, $contactId));
    }

    public function publicUrl(int $teamId, int $contactId): ?string
    {
        if (! $this->exists($teamId, $contactId))
        {
            return null;
        }

        $relative = $this->relativePath($teamId, $contactId);
        $mtime = Storage::disk(self::DISK)->lastModified($relative);
        $url = asset('storage/'.$relative);

        return $mtime !== false ? $url.'?t='.$mtime : $url;
    }

    public function storeFromBase64(Contact $contact, ?string $base64): ?string
    {
        $teamId = (int) ($contact->team_id ?? 0);
        $contactId = (int) ($contact->id ?? 0);
        if ($teamId < 1 || $contactId < 1 || ! is_string($base64) || $base64 === '')
        {
            return null;
        }

        $jpeg = base64_decode($base64, true);
        if ($jpeg === false || base64_encode($jpeg) !== $base64 || strlen($jpeg) < 24
            || strlen($jpeg) > self::MAX_IMAGE_BYTES || ! str_starts_with($jpeg, "\xFF\xD8\xFF"))
        {
            return null;
        }

        $relative = $this->relativePath($teamId, $contactId);
        Storage::disk(self::DISK)->put($relative, $jpeg);
        $this->publishToPublicLink($relative, $jpeg);

        return $this->publicUrl($teamId, $contactId);
    }

    private function publishToPublicLink(string $relative, string $contents): void
    {
        if (app()->environment('testing'))
        {
            return;
        }

        $link = public_path('storage');
        if (is_link($link) && ! is_dir($link))
        {
            return;
        }

        $target = public_path('storage/'.$relative);
        $directory = dirname($target);

        try
        {
            if (! File::isDirectory($directory))
            {
                File::makeDirectory($directory, 0755, true);
            }

            File::put($target, $contents);
        } catch (\Throwable)
        {
            // The bytes are already on the public disk. A broken storage link must not blank the contact card.
        }
    }
}
