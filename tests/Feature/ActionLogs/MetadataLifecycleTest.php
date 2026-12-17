<?php

namespace Tests\Feature\ActionLogs;

use App\Enums\ActionType;
use App\Events\CheckoutableCheckedIn;
use App\Events\CheckoutableCheckedOut;
use App\Exceptions\MissingLogTarget;
use App\Models\Asset;
use App\Models\CustomField;
use App\Models\Location;
use App\Models\User;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Notification;
use RuntimeException;

test('log configuration is consumed before the next update', function (ActionType $action) {
    $asset = Asset::factory()->create(['name' => 'Before']);
    $target = User::factory()->create();
    $location = Location::factory()->create();
    $asset->name = 'After';
    $asset->setLogActionType($action);
    $asset->setLogTarget($target);
    $asset->setLogNote('Handover');
    $asset->setLogActionDate('2025-02-03 04:05:06');
    $asset->setLogQuantity(3);
    $asset->setLogLocation($location);
    $asset->setLogFilename('handover.txt');
    expect($asset->save())->toBeTrue();

    $handover = $asset->assetlog()->where('action_type', $action->value)->sole();
    expect($handover->target_id)->toBe($target->id);
    expect($handover->note)->toBe('Handover');
    expect((string) $handover->action_date)->toBe('2025-02-03 04:05:06');
    expect((int) $handover->quantity)->toBe(3);
    expect($handover->location_id)->toBe($location->id);
    expect($handover->filename)->toBe('handover.txt');

    $asset->name = 'Later';
    expect($asset->save())->toBeTrue();

    $update = $asset->assetlog()->where('action_type', 'update')->sole();
    expect($update->target_id)->toBeNull();
    expect($update->target_type)->toBeNull();
    expect($update->note)->toBeNull();
    expect($update->location_id)->toBeNull();
    expect($update->filename)->toBeNull();
    expect((int) $update->quantity)->toBe(1);
    expect((string) $update->action_date)->not->toBe((string) $handover->action_date);
    expect(json_decode($update->log_meta, true))->toBe(['name' => ['old' => 'After', 'new' => 'Later']]);
    expect($asset->getCheckoutLog())->toBeNull();
    $this->assertHasTheseActionLogs($asset, ['create', $action->value, 'update']);
})->with(['checkout' => [ActionType::Checkout], 'checkin' => [ActionType::CheckinFrom]]);

test('unsaved changes use the locked database values as the log baseline', function () {
    $user = User::factory()->create(['first_name' => 'Original', 'jobtitle' => 'Original title']);
    User::whereKey($user->id)->update(['first_name' => 'Database name', 'jobtitle' => 'Database title']);
    $user->first_name = 'Unsaved name';

    $log = $user->logAndSave(ActionType::Update, function (User $locked): void {
        expect($locked->first_name)->toBe('Unsaved name');
    });

    expect($user->fresh()->first_name)->toBe('Unsaved name');
    expect($user->fresh()->jobtitle)->toBe('Database title');
    expect(json_decode($log->log_meta, true))->toBe(['first_name' => ['old' => 'Database name', 'new' => 'Unsaved name']]);
});

test('callback changes override unsaved changes', function () {
    $user = User::factory()->create(['first_name' => 'Before']);
    $user->first_name = 'Unsaved';

    $log = $user->logAndSave(ActionType::Update, function (User $locked): void {
        $locked->first_name = 'Callback';
    });

    expect($user->fresh()->first_name)->toBe('Callback');
    expect(json_decode($log->log_meta, true))->toBe(['first_name' => ['old' => 'Before', 'new' => 'Callback']]);
});

test('audit automatically diffs changes and snapshots unchanged visible fields', function () {
    Notification::fake();
    $this->actingAs(User::factory()->superuser()->create());
    $visible = CustomField::factory()->create(['display_audit' => true]);
    $hidden = CustomField::factory()->create(['display_audit' => false]);
    $asset = Asset::factory()->hasMultipleCustomFields([$visible, $hidden])->create([
        'name' => 'Before', 'last_audit_date' => '2025-01-01 00:00:00',
    ]);
    $asset->custom_fill([$visible->db_column => 'Unchanged', $hidden->db_column => 'Hidden']);
    expect($asset->save())->toBeTrue();
    $asset->name = 'After';
    $asset->last_audit_date = '2025-02-01 00:00:00';

    $log = $asset->logAudit('Audit', null);

    expect(json_decode($log->log_meta, true))->toBe([
        'name' => ['old' => 'Before', 'new' => 'After'],
        '_audit_snapshot' => [$visible->db_column => 'Unchanged'],
    ]);
    expect($asset->fresh()->name)->toBe('After');
});

test('audit snapshot and diff both contain a changed visible field', function () {
    Notification::fake();
    $this->actingAs(User::factory()->superuser()->create());
    $field = CustomField::factory()->create(['display_audit' => true]);
    $asset = Asset::factory()->hasMultipleCustomFields([$field])->create();
    $asset->custom_fill([$field->db_column => 'Before']);
    expect($asset->save())->toBeTrue();
    $asset->custom_fill([$field->db_column => 'After']);

    $log = $asset->logAudit(null, null);

    expect(json_decode($log->log_meta, true))->toBe([
        $field->db_column => ['old' => 'Before', 'new' => 'After'],
        '_audit_snapshot' => [$field->db_column => 'After'],
    ]);
});

test('transferred changes are not saved when the callback fails', function () {
    $user = User::factory()->create(['first_name' => 'Before']);
    $user->first_name = 'Unsaved';

    try {
        $user->logAndSave(ActionType::Update, function (User $locked): void {
            $locked->saveOrFail();
            throw new RuntimeException('Callback failed');
        });
        $this->fail('The callback failure should propagate.');
    } catch (RuntimeException $exception) {
        expect($exception->getMessage())->toBe('Callback failed');
    }

    expect($user->fresh()->first_name)->toBe('Before');
    expect($user->first_name)->toBe('Unsaved');
    $this->assertDatabaseMissing('action_logs', ['item_type' => User::class, 'item_id' => $user->id, 'action_type' => 'update']);
});

test('checkout metadata is saved before its event without an extra update', function () {
    Notification::fake();
    $asset = Asset::factory()->create(['name' => 'Before', 'serial' => 'Original serial']);
    $target = User::factory()->create();
    $asset->name = 'After';
    $asset->serial = 'Not shown in checkout metadata';

    $log = $asset->logCheckout('Handed over', $target, '2025-02-03 04:05:06');
    $event = new CheckoutableCheckedOut($asset, $target, null, 'Handed over');

    expect($event->checkoutlog->id)->toBe($log->id);
    $metadata = json_decode($log->log_meta, true);
    expect(array_intersect_key($metadata, ['name' => true]))->toBe(['name' => ['old' => 'Before', 'new' => 'After']]);
    expect($metadata['action_date']['new'])->toBe('2025-02-03 04:05:06');
    expect($metadata)->not->toHaveKey('serial');
    expect((string) $log->action_date)->toBe('2025-02-03 04:05:06');
    expect($asset->fresh()->name)->toBe('After');
    $this->assertHasTheseActionLogs($asset, ['create', 'checkout']);
});

test('checkout target validation precedes the model write', function () {
    $asset = Asset::factory()->create(['name' => 'Before']);
    $asset->name = 'After';
    $asset->setLogActionType(ActionType::Checkout);

    try {
        $asset->save();
        $this->fail('A checkout requires a persisted target.');
    } catch (MissingLogTarget $exception) {
        expect($exception->getMessage())->toBe('All checkout logs require a persisted target.');
    }

    expect($asset->fresh()->name)->toBe('Before');
    $this->assertHasTheseActionLogs($asset, ['create']);
});

test('asset checkout and checkin accept string actor ids', function () {
    Event::fake([CheckoutableCheckedOut::class, CheckoutableCheckedIn::class]);
    $actor = User::factory()->create();
    $target = User::factory()->create();
    $asset = Asset::factory()->create();

    expect($asset->checkOut($target, (string) $actor->id))->toBeTrue();
    Event::assertDispatched(CheckoutableCheckedOut::class, fn ($event) => $event->checkedOutBy->is($actor));

    expect($asset->checkIn((string) $actor->id))->toBeTrue();
    Event::assertDispatched(CheckoutableCheckedIn::class, fn ($event) => $event->checkedInBy->is($actor));
    $this->assertHasTheseActionLogs($asset, ['create', 'checkout', 'checkin from']);
});
