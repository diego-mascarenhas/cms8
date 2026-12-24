<?php

namespace Tests\Unit;

use App\Helpers\AvatarHelper;
use App\Jobs\FetchWhatsAppProfilePhotoJob;
use App\Models\Contact;
use App\Models\User;
use App\Services\Contacts\ContactPhotoStore;
use App\Services\WhatsApp\LocalWhatsAppGateway;
use App\Services\WhatsApp\WhatsAppProfilePhotoStore;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Storage;
use Mockery;
use Tests\TestCase;

class ContactAvatarUrlTest extends TestCase
{
    public function test_generated_avatar_escapes_markup_in_the_name(): void
    {
        $encoded = substr(AvatarHelper::generate('< Resumir', 40), strlen('data:image/svg+xml;base64,'));
        $svg = base64_decode($encoded, true);

        $this->assertIsString($svg);
        $this->assertStringContainsString('&lt;R', $svg);
        $this->assertStringNotContainsString('><', $svg);
        $this->assertStringContainsString('y="25.76"', $svg);
        $this->assertStringNotContainsString('dominant-baseline', $svg);
    }

    public function test_falls_back_to_generated_initials_without_whatsapp_photo(): void
    {
        Storage::fake('public');

        $contact = new Contact;
        $contact->team_id = 3;
        $contact->phone = 5491100000001;
        $contact->name = 'Prueba Categoria';

        $this->assertSame(AvatarHelper::generate('Prueba Categoria', 100), $contact->avatarUrl());
    }

    public function test_a_broken_public_storage_link_does_not_fail_the_photo_store(): void
    {
        Storage::fake('public');
        $this->app['env'] = 'local';

        $link = public_path('storage');
        $target = is_link($link) ? readlink($link) : null;
        if (is_link($link))
        {
            unlink($link);
        }
        symlink(sys_get_temp_dir().'/cms8-missing-storage', $link);

        try
        {
            $png = 'iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR42mP8z8BQDwAEhQGAhKmMIQAAAABJRU5ErkJggg==';
            $url = app(WhatsAppProfilePhotoStore::class)->storeFromBase64(3, '5491100000099', $png, 'image/jpeg');

            $this->assertNotNull($url);
            $this->assertStringContainsString('whatsapp/avatars/3/5491100000099.jpg', $url);
            Storage::disk('public')->assertExists('whatsapp/avatars/3/5491100000099.jpg');
            $this->assertFileDoesNotExist(storage_path('app/public/whatsapp/avatars/3/5491100000099.jpg'));
        } finally
        {
            if (is_link($link))
            {
                unlink($link);
            }
            if (is_string($target) && $target !== '')
            {
                symlink($target, $link);
            }
        }
    }

    public function test_profile_photo_fetch_leaves_the_rest_for_the_next_open(): void
    {
        Storage::fake('public');
        Cache::flush();

        $phones = [];
        for ($i = 0; $i < 10; $i++)
        {
            $phones[] = '54911000010'.$i;
        }

        $seen = [];
        $gateway = Mockery::mock(LocalWhatsAppGateway::class, ['http://127.0.0.1', null, 3]);
        $gateway->shouldReceive('fetchProfilePictures')->twice()->andReturnUsing(function (array $batch) use (&$seen): array
        {
            $seen[] = $batch;

            return [];
        });

        $store = app(WhatsAppProfilePhotoStore::class);
        $store->hydrateFromGateway($gateway, 3, $phones);
        $store->hydrateFromGateway($gateway, 3, $phones);

        $this->assertCount(8, $seen[0]);
        $this->assertSame($phones[0], $seen[0][0]);
        $this->assertSame([$phones[8], $phones[9]], $seen[1]);
    }

    public function test_missing_photo_is_cached_per_team_for_one_day(): void
    {
        Storage::fake('public');
        $store = app(WhatsAppProfilePhotoStore::class);
        $phone = '34600111222';
        $gateway = Mockery::mock(LocalWhatsAppGateway::class, ['http://127.0.0.1', null, 3]);
        $gateway->shouldReceive('fetchProfilePictures')->twice()->with([$phone])->andReturn([]);

        $store->hydrateFromGateway($gateway, 3, [$phone, '+34 600 111 222']);
        $this->travel(86399)->seconds();
        $store->hydrateFromGateway($gateway, 3, [$phone]);
        $this->assertFalse($store->shouldFetch(3, $phone));
        $this->assertTrue($store->shouldFetch(4, $phone));
        $this->assertFalse(FetchWhatsAppProfilePhotoJob::dispatchForPhone(3, $phone));

        $this->travel(1)->second();
        $this->assertTrue($store->shouldFetch(3, $phone));
        $store->hydrateFromGateway($gateway, 3, [$phone]);
    }

    public function test_expired_photo_falls_back_to_initials_without_extending_its_lifetime_on_messages(): void
    {
        Storage::fake('public');
        $store = app(WhatsAppProfilePhotoStore::class);
        $contact = new Contact;
        $contact->team_id = 3;
        $contact->phone = '541171024567';
        $contact->name = 'Jose Maria';
        $phone = '5491171024567';
        $photo = base64_encode('avatar');
        $store->storeFromBase64(3, $phone, $photo, 'image/jpeg');
        $this->travel(23)->hours();
        $this->assertNull($contact->whatsAppAvatarPhoneToFetch());
        $store->storeFromBase64(3, $phone, base64_encode('replacement'), 'image/jpeg');
        $this->assertSame('avatar', Storage::disk('public')->get($store->relativePath(3, $phone)));

        $this->travel(1)->hour();
        $this->assertSame($phone, $contact->whatsAppAvatarPhoneToFetch());
        $this->assertSame(AvatarHelper::generate('Jose Maria', 100), $contact->avatarUrl());
    }

    public function test_prefers_the_captured_contact_photo_over_whatsapp(): void
    {
        Storage::fake('public');

        $contact = new Contact;
        $contact->id = 21;
        $contact->team_id = 3;
        $contact->phone = 5491100000001;
        $contact->name = 'Prueba Categoria';

        $png = 'iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR42mP8z8BQDwAEhQGAhKmMIQAAAABJRU5ErkJggg==';
        app(WhatsAppProfilePhotoStore::class)->storeFromBase64(3, '5491100000001', $png, 'image/png');

        $image = imagecreatetruecolor(12, 12);
        $color = imagecolorallocate($image, 40, 40, 40);
        imagefilledrectangle($image, 0, 0, 11, 11, $color);
        ob_start();
        imagejpeg($image, null, 70);
        $jpeg = base64_encode((string) ob_get_clean());
        imagedestroy($image);
        app(ContactPhotoStore::class)->storeFromBase64($contact, $jpeg);

        $url = $contact->avatarUrl();

        $this->assertStringContainsString('contacts/photos/3/21.jpg', $url);
        $this->assertStringNotContainsString('whatsapp/avatars/3/5491100000001.jpg', $url);
        $this->assertStringNotContainsString('data:image/svg+xml', $url);
    }

    public function test_uses_stored_whatsapp_profile_photo_when_present(): void
    {
        Storage::fake('public');

        $contact = new Contact;
        $contact->team_id = 3;
        $contact->phone = 5491100000001;
        $contact->name = 'Prueba Categoria';

        $png = 'iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR42mP8z8BQDwAEhQGAhKmMIQAAAABJRU5ErkJggg==';
        app(WhatsAppProfilePhotoStore::class)->storeFromBase64(3, '5491100000001', $png, 'image/png');

        $url = $contact->avatarUrl();

        $this->assertStringContainsString('whatsapp/avatars/3/5491100000001.jpg', $url);
        $this->assertStringNotContainsString('data:image/svg+xml', $url);
    }

    public function test_uses_linked_user_phone_when_contact_phone_is_empty(): void
    {
        Storage::fake('public');

        $user = new User;
        $user->phone = '5491100000002';

        $contact = new Contact;
        $contact->team_id = 3;
        $contact->phone = null;
        $contact->name = 'Sin Telefono';
        $contact->setRelation('user', $user);

        $png = 'iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR42mP8z8BQDwAEhQGAhKmMIQAAAABJRU5ErkJggg==';
        app(WhatsAppProfilePhotoStore::class)->storeFromBase64(3, '5491100000002', $png, 'image/png');

        $url = $contact->avatarUrl();

        $this->assertStringContainsString('whatsapp/avatars/3/5491100000002.jpg', $url);
        $this->assertStringNotContainsString('data:image/svg+xml', $url);
    }

    public function test_uses_argentina_whatsapp_number_when_crm_phone_omits_the_mobile_nine(): void
    {
        Storage::fake('public');

        $contact = new Contact;
        $contact->team_id = 3;
        $contact->phone = '541171024567';
        $contact->name = 'Jose Maria';

        $png = 'iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR42mP8z8BQDwAEhQGAhKmMIQAAAABJRU5ErkJggg==';
        app(WhatsAppProfilePhotoStore::class)->storeFromBase64(3, '5491171024567', $png, 'image/png');

        $url = $contact->avatarUrl();

        $this->assertStringContainsString('whatsapp/avatars/3/5491171024567.jpg', $url);
        $this->assertStringNotContainsString('data:image/svg+xml', $url);
    }

    public function test_dispatch_for_contact_skips_when_phone_is_missing(): void
    {
        Bus::fake();

        $contact = new Contact;
        $contact->team_id = 3;
        $contact->phone = null;

        FetchWhatsAppProfilePhotoJob::dispatchForContact($contact);

        Bus::assertNotDispatched(FetchWhatsAppProfilePhotoJob::class);
    }
}
