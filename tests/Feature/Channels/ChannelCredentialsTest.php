<?php

namespace Tests\Feature\Channels;

use App\Channels\Data\CredentialSet;
use App\Channels\Exceptions\ChannelException;
use App\Channels\SecretRedactor;
use App\Jobs\Channels\PullChannelOrders;
use App\Models\ChannelAccount;
use App\Models\ChannelSyncRun;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Tests\TestCase;

/** Token toko: terenkripsi di basis data, tidak bocor ke JSON, antrean, atau log galat. */
class ChannelCredentialsTest extends TestCase
{
    use InteractsWithChannels;
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpFakeChannel();
    }

    public function test_credentials_are_encrypted_at_rest_and_readable_only_through_the_model(): void
    {
        $account = $this->account('SHOP-1');

        $raw = DB::table('channel_accounts')->where('id', $account->id)->value('credentials');
        $this->assertStringNotContainsString('AT-SHOP-1-rahasia-sekali', $raw);
        $this->assertStringNotContainsString('access_token', $raw);

        $this->assertSame('AT-SHOP-1-rahasia-sekali', $account->credential('access_token'));
    }

    public function test_credentials_never_appear_in_arrays_json_or_dumps(): void
    {
        $account = $this->account('SHOP-1');

        $this->assertArrayNotHasKey('credentials', $account->toArray());
        $this->assertStringNotContainsString('rahasia-sekali', $account->toJson());
        $this->assertStringNotContainsString('rahasia-sekali', print_r($account, true));
        $this->assertStringNotContainsString('rahasia-sekali', print_r(new CredentialSet(['access_token' => 'rahasia-sekali']), true));
    }

    public function test_credentials_cannot_be_mass_assigned(): void
    {
        $account = ChannelAccount::create([
            'channel' => 'fake', 'external_shop_id' => 'S', 'name' => 'S',
            'credentials' => ['access_token' => 'disusupkan'],
        ]);

        $this->assertNull($account->refresh()->credentials);
    }

    public function test_credential_sets_refuse_to_be_serialized(): void
    {
        $this->expectException(\LogicException::class);

        serialize(new CredentialSet(['access_token' => 'x']));
    }

    public function test_queued_jobs_carry_ids_not_tokens(): void
    {
        Queue::fake();
        $account = $this->account('SHOP-1');

        PullChannelOrders::dispatch(1, $account->id);

        Queue::assertPushed(PullChannelOrders::class, function (PullChannelOrders $job) {
            $payload = serialize($job);

            return ! str_contains($payload, 'rahasia-sekali') && $job->tenantId === 1;
        });
    }

    public function test_tokens_echoed_in_marketplace_errors_are_redacted_before_storage(): void
    {
        $account = $this->account('SHOP-1');
        $this->fake->failNextWith(new ChannelException(
            'invalid request ?access_token=AT-SHOP-1-rahasia-sekali&sign=abc123def456 Authorization: Bearer xyzTOKEN987'
        ));

        (new PullChannelOrders(1, $account->id))->handle();

        $run = ChannelSyncRun::latest('id')->first();
        $this->assertSame('failed', $run->status);
        foreach (['AT-SHOP-1-rahasia-sekali', 'abc123def456', 'xyzTOKEN987'] as $secret) {
            $this->assertStringNotContainsString($secret, $run->error);
            $this->assertStringNotContainsString($secret, (string) $account->refresh()->last_error);
        }
        $this->assertStringContainsString('[disembunyikan]', $run->error);
    }

    public function test_redactor_masks_stored_secret_values_even_without_a_key_name(): void
    {
        $account = $this->account('SHOP-1', secrets: ['access_token' => 'tokenpolos123']);

        $this->assertSame('gagal untuk [disembunyikan]', SecretRedactor::message('gagal untuk tokenpolos123', $account));
    }

    public function test_unexpected_driver_errors_are_rethrown_without_the_token(): void
    {
        $account = $this->account('SHOP-1');
        $this->fake->failNextWith(new \RuntimeException('cURL error 28 for https://api.example/orders?access_token=AT-SHOP-1-rahasia-sekali'));

        try {
            (new PullChannelOrders(1, $account->id))->handle();
            $this->fail('Galat seharusnya dilempar ulang.');
        } catch (ChannelException $e) {
            $this->assertStringNotContainsString('rahasia-sekali', $e->getMessage());
            $this->assertNull($e->getPrevious());
        }

        $this->assertStringNotContainsString('rahasia-sekali', (string) ChannelSyncRun::latest('id')->value('error'));
        $this->assertSame(1, $account->refresh()->consecutive_failures);
    }
}
