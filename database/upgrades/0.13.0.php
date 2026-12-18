<?php

declare(strict_types=1);

use Illuminate\Database\Connection;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Database\Schema\Builder;

/*
 * Brings a 0.12.x database to 0.13.0: the trial device ledger — one free test a phone, for good, across the whole
 * installation (`trial_device_ledger`, its `device_hash` unique: the HMAC of a device's id, never the id itself) and
 * the tries a spent phone was refused (`trial_device_attempts`); and a referral commission's settlement standing
 * (`referral_commissions.status` — pending, released, reversed — with `available_at`, `released_at` and
 * `pending_notified_at`, and the settlement task's index). The commissions already there are `released`, as they
 * were paid at once, with no dates. No row is carried over: a test given before has no
 * device and none can be made for it after the fact, so the ledger starts the day it is switched on. See
 * docs/Database.md for the rules an upgrade keeps.
 *
 * Every step adds one table, index or foreign key, only when the database lacks it, so a run that stopped half-way is
 * simply run again: each table is made as schema.php makes it, then each of its indexes and keys is added again if
 * MySQL had not got to it (as 0.9.0.php does).
 */
return static function (Builder $schema, Connection $db): void {
    $createTable = static function (string $table, Closure $columns) use ($schema): void {
        if (!$schema->hasTable($table)) {
            $schema->create($table, $columns);
        }
    };

    /**
     * @param list<string> $columns
     * @param string|null $name As schema.php names it; null for Laravel's usual name
     */
    $addIndex = static function (string $table, array $columns, bool $unique = false, ?string $name = null) use ($schema): void {
        if (!$schema->hasIndex($table, $columns, $unique ? 'unique' : null)) {
            $schema->table($table, static fn(Blueprint $blueprint) => $unique ? $blueprint->unique($columns, $name) : $blueprint->index($columns, $name));
        }
    };

    // `$onDelete` as schema.php's restrictOnDelete() and nullOnDelete() write it; the key gets Laravel's usual name.
    $addForeignKey = static function (string $table, string $column, string $references, string $onDelete) use ($schema): void {
        foreach ($schema->getForeignKeys($table) as $key) {
            if ($key['columns'] === [$column]) {
                return;
            }
        }
        $schema->table($table, static fn(Blueprint $blueprint) => $blueprint->foreign($column)->references('id')->on($references)->onDelete($onDelete));
    };

    $createTable('trial_device_ledger', static function (Blueprint $table): void {
        $table->bigIncrements('id');
        $table->string('device_hash', 64)->unique();
        $table->foreignId('bot_id')->default(1)->constrained('bots')->restrictOnDelete();
        $table->foreignId('user_id')->nullable()->constrained('users')->nullOnDelete();
        $table->foreignId('test_account_id')->nullable()->constrained('test_accounts')->nullOnDelete();
        $table->string('status', 16)->default('claimed');
        $table->string('attestation', 32)->nullable();
        $table->string('device_model', 128)->nullable();
        $table->timestamp('claimed_at')->nullable();
        $table->timestamp('issued_at')->nullable();
        $table->string('exception_by', 191)->nullable();
        $table->string('exception_reason', 500)->nullable();
        $table->timestamp('exception_at')->nullable();
        $table->timestamps();

        $table->index(['status', 'claimed_at']);
        $table->index('user_id');
        $table->index('test_account_id');
    });

    $createTable('trial_device_attempts', static function (Blueprint $table): void {
        $table->bigIncrements('id');
        $table->string('device_hash', 64);
        $table->foreignId('bot_id')->default(1)->constrained('bots')->restrictOnDelete();
        $table->foreignId('user_id')->nullable()->constrained('users')->nullOnDelete();
        $table->string('reason', 32);
        $table->timestamp('created_at')->nullable();

        $table->index(['device_hash', 'created_at'], 'trial_device_attempts_device_index');
        $table->index(['bot_id', 'created_at']);
        $table->index('user_id');
    });

    // MySQL makes a table, then each of its indexes and keys, as statements of their own: a run that stopped between
    // them is completed here — every index, then every foreign key, each added only while it is missing (indexes
    // first: a foreign key without a usable index gets one of its own).
    $addIndex('trial_device_ledger', ['device_hash'], unique: true);
    $addIndex('trial_device_ledger', ['status', 'claimed_at']);
    $addIndex('trial_device_ledger', ['user_id']);
    $addIndex('trial_device_ledger', ['test_account_id']);
    $addIndex('trial_device_attempts', ['device_hash', 'created_at'], name: 'trial_device_attempts_device_index');
    $addIndex('trial_device_attempts', ['bot_id', 'created_at']);
    $addIndex('trial_device_attempts', ['user_id']);
    $addForeignKey('trial_device_ledger', 'bot_id', 'bots', 'restrict');
    $addForeignKey('trial_device_ledger', 'user_id', 'users', 'set null');
    $addForeignKey('trial_device_ledger', 'test_account_id', 'test_accounts', 'set null');
    $addForeignKey('trial_device_attempts', 'bot_id', 'bots', 'restrict');
    $addForeignKey('trial_device_attempts', 'user_id', 'users', 'set null');

    // A commission's settlement standing, each column only while it is missing; the rows there take the default
    // `released` — they were credited at once — and no dates, which is what they were.
    $commissionColumns = [
        'status' => static fn(Blueprint $table) => $table->string('status', 16)->default('released')->after('commission'),
        'available_at' => static fn(Blueprint $table) => $table->timestamp('available_at')->nullable()->after('status'),
        'released_at' => static fn(Blueprint $table) => $table->timestamp('released_at')->nullable()->after('available_at'),
        'pending_notified_at' => static fn(Blueprint $table) => $table->timestamp('pending_notified_at')->nullable()->after('released_at'),
    ];
    foreach ($commissionColumns as $column => $add) {
        if (!$schema->hasColumn('referral_commissions', $column)) {
            $schema->table('referral_commissions', $add);
        }
    }
    $addIndex('referral_commissions', ['status', 'available_at'], name: 'referral_commissions_settlement_index');
};
