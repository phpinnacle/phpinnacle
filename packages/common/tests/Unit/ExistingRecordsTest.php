<?php

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Validator;
use PHPinnacle\Common\Rules\ExistingRecords;
use Tests\TestCase;

uses(TestCase::class);

final class ExistingRecordFixture extends Model
{
    public $timestamps = false;

    protected static function booted(): void
    {
        self::addGlobalScope('visible', fn (Builder $query) => $query->where('is_visible', true));
    }
}

function existing_record(bool $isVisible = true): int
{
    $record = new ExistingRecordFixture;
    $record->is_visible = $isVisible;
    $record->save();

    return $record->id;
}

function passes_existing_records(mixed $value): bool
{
    return Validator::make(['value' => $value], ['value' => [new ExistingRecords(ExistingRecordFixture::class)]])
        ->passes();
}

beforeEach(function () {
    Schema::create('existing_record_fixtures', function (Blueprint $table) {
        $table->id();
        $table->boolean('is_visible');
    });
});

it('accepts a key or a list of keys of visible records', function () {
    $first = existing_record();
    $second = existing_record();

    expect(passes_existing_records($first))
        ->toBeTrue()
        ->and(passes_existing_records([$first, $second, $first]))
        ->toBeTrue()
        ->and(passes_existing_records([]))
        ->toBeTrue();
});

it('rejects keys of missing records or records hidden by global scopes', function () {
    $visible = existing_record();
    $hidden = existing_record(isVisible: false);

    expect(passes_existing_records($hidden))
        ->toBeFalse()
        ->and(passes_existing_records([$visible, $hidden]))
        ->toBeFalse()
        ->and(passes_existing_records([$visible, $hidden + 100]))
        ->toBeFalse();
});

it('rejects non-scalar keys', function () {
    expect(passes_existing_records([[existing_record()]]))->toBeFalse();
});
