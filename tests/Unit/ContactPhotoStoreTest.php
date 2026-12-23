<?php

namespace Tests\Unit;

use App\Models\Contact;
use App\Services\Contacts\ContactPhotoStore;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

class ContactPhotoStoreTest extends TestCase
{
    public function test_stores_a_jpeg_and_returns_a_public_url(): void
    {
        Storage::fake('public');

        $contact = new Contact;
        $contact->id = 18;
        $contact->team_id = 3;

        $url = app(ContactPhotoStore::class)->storeFromBase64($contact, $this->jpegBase64());

        $this->assertNotNull($url);
        $this->assertStringContainsString('contacts/photos/3/18.jpg', $url);
        Storage::disk('public')->assertExists('contacts/photos/3/18.jpg');
        $this->assertSame($url, $contact->contactPhotoUrl());
        $this->assertSame($url, $contact->avatarUrl());
        $this->assertSame($url, $contact->storedPhotoUrl());
    }

    public function test_rejects_a_png_and_leaves_the_contact_without_a_photo(): void
    {
        Storage::fake('public');

        $contact = new Contact;
        $contact->id = 18;
        $contact->team_id = 3;
        $contact->name = 'Ana García';

        $png = 'iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR42mP8z8BQDwAEhQGAhKmMIQAAAABJRU5ErkJggg==';

        $this->assertNull(app(ContactPhotoStore::class)->storeFromBase64($contact, $png));
        Storage::disk('public')->assertMissing('contacts/photos/3/18.jpg');
        $this->assertNull($contact->contactPhotoUrl());
    }

    public function test_a_later_jpeg_replaces_the_stored_photo(): void
    {
        Storage::fake('public');

        $contact = new Contact;
        $contact->id = 18;
        $contact->team_id = 3;
        $store = app(ContactPhotoStore::class);

        $store->storeFromBase64($contact, $this->jpegBase64(40, 20));
        $first = Storage::disk('public')->get('contacts/photos/3/18.jpg');
        $store->storeFromBase64($contact, $this->jpegBase64(80, 200));
        $second = Storage::disk('public')->get('contacts/photos/3/18.jpg');

        $this->assertNotSame($first, $second);
        $this->assertNotNull($contact->contactPhotoUrl());
    }

    private function jpegBase64(int $quality = 70, int $shade = 40): string
    {
        $image = imagecreatetruecolor(12, 12);
        $color = imagecolorallocate($image, $shade, $shade, $shade);
        imagefilledrectangle($image, 0, 0, 11, 11, $color);
        ob_start();
        imagejpeg($image, null, $quality);
        $bytes = (string) ob_get_clean();
        imagedestroy($image);

        return base64_encode($bytes);
    }
}
