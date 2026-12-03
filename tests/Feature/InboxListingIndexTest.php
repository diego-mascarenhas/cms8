<?php

namespace Tests\Feature;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

class InboxListingIndexTest extends TestCase
{
    use RefreshDatabase;

    public function test_inbox_listing_indexes_exist(): void
    {
        $this->assertTrue(Schema::hasIndex('conversations', 'conversations_inbound_party_idx'));
        $this->assertTrue(Schema::hasIndex('conversations', 'conversations_outbound_party_idx'));
        $this->assertTrue(Schema::hasIndex('contact_sentiment_histories', 'contact_sentiment_histories_contact_id_idx'));
    }
}
