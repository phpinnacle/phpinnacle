<?php

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Schema;
use Phiki\Grammar\Grammar;
use PHPinnacle\Casus\Enums\ExceptionStatus;
use PHPinnacle\Casus\Enums\HttpMethod;
use PHPinnacle\Casus\Models\Exception as ExceptionRecord;
use PHPinnacle\Casus\Notifications\ExceptionReported;
use PHPinnacle\Casus\Services\ExceptionReporter;
use Tests\TestCase;

uses(TestCase::class);

class CasusTenant extends Model
{
    public $timestamps = false;
}

beforeEach(function () {
    Schema::dropIfExists('exceptions');

    foreach (glob(__DIR__ . '/../../database/migrations/*.php') as $migration) {
        (require $migration)->up();
    }
});

afterEach(function () {
    Model::clearBootedModels();
});

it('rolls back and recreates the complete exception schema', function () {
    $migration = require __DIR__ . '/../../database/migrations/create_casus_tables.php';
    $migration->down();

    expect(Schema::hasTable('exceptions'))->toBeFalse();

    $migration->up();

    expect(Schema::hasColumns('exceptions', ['fingerprint', 'occurrences', 'status', 'note']))->toBeTrue();
});

it('records exceptions when their context serializes to a scalar', function () {
    $error = new class extends RuntimeException {
        public function context(): JsonSerializable
        {
            return new class implements JsonSerializable {
                public function jsonSerialize(): string
                {
                    return 'external-context';
                }
            };
        }
    };

    ExceptionRecord::report($error);

    expect(ExceptionRecord::query()->sole()->context)->toBe([]);
});

it('preserves structured exception context', function () {
    $error = new class extends RuntimeException {
        public function context(): object
        {
            return (object) ['order' => (object) ['id' => 42]];
        }
    };

    ExceptionRecord::report($error);

    expect(ExceptionRecord::query()->sole()->context)->toBe(['order' => ['id' => 42]]);
});

it('selects body grammar from request headers and handles redacted headers', function () {
    $record = new ExceptionRecord;
    $record->method = HttpMethod::Post;
    $record->headers = ['content-type' => ['application/json']];

    expect($record->bodyGrammar())->toBe(Grammar::Json);

    $record->headers = ['content-type' => '[hidden]'];

    expect($record->bodyGrammar())->toBeNull();
});

it('builds a redacted request snapshot including the Livewire origin', function () {
    config()->set('phpinnacle-casus.redaction', [
        'replacement' => '[hidden]',
        'keys' => ['authorization', 'password', 'session', 'token'],
    ]);

    $hidden = '[hidden]';
    $credential = implode('-', ['body', 'value']);
    $body = [
        'components' => [[
            'snapshot' => json_encode(['memo' => ['path' => 'orders/42', 'method' => 'DELETE']]),
        ]],
        'password' => $credential,
        'name' => 'Ada',
    ];
    $request = Request::create(
        '/livewire/update?api_token=query-secret&filter=active',
        'POST',
        [],
        ['laravel_session' => 'cookie-secret', 'theme' => 'dark'],
        server: [
            'HTTP_AUTHORIZATION' => 'Bearer header-secret',
            'HTTP_X_LIVEWIRE' => 'true',
            'CONTENT_TYPE' => 'application/json',
        ],
        content: json_encode($body),
    );
    app()->instance('request', $request);

    $snapshot = app(ExceptionReporter::class)->requestSnapshot($request);
    expect($snapshot)
        ->method->toBe(HttpMethod::Delete)
        ->path->toBe('orders/42')
        ->query->toBe(['api_token' => $hidden, 'filter' => 'active'])
        ->cookies->toBe(['laravel_session' => $hidden, 'theme' => 'dark'])->and(
            $snapshot['headers']['authorization'],
        )->toBe($hidden)->and(json_decode($snapshot['body'], associative: true)['password'])->toBe($hidden);

    $formRequest = Request::create(
        '/submit',
        'POST',
        server: ['CONTENT_TYPE' => 'application/x-www-form-urlencoded'],
        content: http_build_query(['password' => $credential, 'name' => 'Ada']),
    );
    app()->instance('request', $formRequest);

    expect(app(ExceptionReporter::class)->requestSnapshot($formRequest)['body'])
        ->toBe('password=%5Bhidden%5D&name=Ada');
});

it('groups repeated exceptions, preserves triage, and notifies at the threshold', function () {
    Notification::fake();
    config()->set('phpinnacle-casus.notifications', [
        'mail' => 'ops@example.com',
        'repeat_threshold' => 2,
    ]);

    $error = new RuntimeException('Database unavailable');

    ExceptionRecord::report($error);

    $exception = ExceptionRecord::query()->sole();
    $exception->update([
        'status' => ExceptionStatus::Acknowledged,
        'note' => 'Investigating',
    ]);

    ExceptionRecord::report($error);

    expect(ExceptionRecord::query()->count())
        ->toBe(1)
        ->and($exception->refresh()->occurrences)
        ->toBe(2)
        ->and($exception->status)
        ->toBe(ExceptionStatus::Acknowledged)
        ->and($exception->note)
        ->toBe('Investigating')
        ->and($exception->fingerprint)
        ->toHaveLength(64);

    Notification::assertSentOnDemandTimes(ExceptionReported::class, 2);
});

it('groups repeated exceptions within the tenant assigned by model events', function () {
    Schema::create('casus_tenants', function (Blueprint $table) {
        $table->id();
    });
    $default = new CasusTenant;
    $default->save();
    $tenant = new CasusTenant;
    $tenant->save();
    config()->set('phpinnacle-casus.tenancy', ['model' => CasusTenant::class, 'default' => $default->id]);
    Schema::drop('exceptions');
    (require __DIR__ . '/../../database/migrations/create_casus_tables.php')->up();
    ExceptionRecord::addGlobalScope('tenant', fn (Builder $query) => $query->where('tenant_id', $tenant->id));
    ExceptionRecord::creating(fn (ExceptionRecord $record) => $record->setAttribute('tenant_id', $tenant->id));
    $error = new RuntimeException('Tenant failure');

    ExceptionRecord::report($error);
    ExceptionRecord::report($error);

    expect(ExceptionRecord::query()->sole())
        ->tenant_id->toBe($tenant->id)
        ->occurrences->toBe(2);
});

it('prunes expired exceptions hidden by global scopes', function () {
    ExceptionRecord::report(new RuntimeException('Expired'));
    ExceptionRecord::query()->update(['occurred_at' => now()->subDays(31)]);
    ExceptionRecord::addGlobalScope('tenant', fn (Builder $query) => $query->whereRaw('1 = 0'));

    new ExceptionRecord()->pruneAll();

    expect(ExceptionRecord::query()->withoutGlobalScopes()->count())->toBe(0);
});

it('keeps PHP reporting best-effort when persistence fails', function () {
    Schema::drop('exceptions');

    expect(fn () => ExceptionRecord::report(new RuntimeException('Failed')))->not->toThrow(Throwable::class);
});
