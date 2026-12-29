<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Only on MariaDB; SQLite and PostgreSQL already work this way, so nothing changes there.
 *
 *  - Addresses, codes, keys and references are compared letter for letter. MariaDB's own rule treats jose@ and josé@ as one address, and AB-1 and ab-1 as
 *    one code.
 *  - A long text may be longer than the 64 KB MariaDB gives a `text` column.
 *
 * It can run more than once.
 */
return new class extends Migration
{
    private const LETTER_FOR_LETTER = [
        'users' => ['email', 'infodot_user_uuid'], 'password_reset_tokens' => ['email'], 'team_invitations' => ['email'], 'teams' => ['infodot_team_uuid'],
        'safety_guardian_invitations' => ['email', 'token_hash'], 'personal_access_tokens' => ['token'],
        'dotsso_claims' => ['claim_id', 'user_key', 'email'], 'dotconnect_events' => ['event_id'], 'cache' => ['key'], 'cache_locks' => ['key'],
        'academic_levels' => ['code'], 'academic_stages' => ['code'], 'countries' => ['code'], 'curricula' => ['code'], 'languages' => ['code'],
        'qualification_frameworks' => ['code'], 'academic_topics' => ['slug'], 'subjects' => ['slug'], 'learning_courses' => ['slug'],
        'learning_certificates' => ['code'], 'teach_referral_links' => ['code'], 'legacy_subject_level_map' => ['legacy_level'],
        'past_papers' => ['source_url_hash', 'paper_key'], 'tutor_profiles' => ['public_handle'],
        'classrooms' => ['room_key'], 'comms_deliveries' => ['event_key', 'collapse_key', 'provider_id'], 'comms_push_subscriptions' => ['endpoint_hash'],
        'community_groups' => ['invite_code'], 'community_rooms' => ['invite_code', 'subject_key'], 'community_sessions' => ['uid'],
        'marketplace_idempotency_keys' => ['scope', 'idempotency_key', 'request_hash'],
        'money_coupons' => ['code'], 'money_credit_grants' => ['idempotency_key'], 'money_orders' => ['uuid', 'idempotency_key'], 'money_refunds' => ['idempotency_key', 'provider_refund_id'],
        'money_ledger_journals' => ['idempotency_key'], 'money_disputes' => ['provider_dispute_id', 'reference'], 'money_earnings' => ['source_key'],
        'money_finance_issues' => ['dedupe_key'], 'money_payments' => ['reference', 'provider_transaction_id'], 'money_payouts' => ['reference', 'transfer_code'],
        'money_receipts' => ['number'], 'money_sequences' => ['name'], 'money_webhook_events' => ['event_key', 'reference'],
        'safety_incidents' => ['reference'], 'safety_audit_log' => ['hash', 'prev_hash'],
    ];

    public function up(): void
    {
        if (! in_array(DB::getDriverName(), ['mysql', 'mariadb'], true)) {
            return;
        }

        $columns = DB::select('select table_name as t, column_name as c, column_type as type, is_nullable as empty_allowed, column_default as standard from information_schema.columns where table_schema = database() order by table_name, ordinal_position');

        foreach ($columns as $column) {
            if ($column->type === 'text') {
                $this->modify($column, 'mediumtext');
            } elseif (in_array($column->c, self::LETTER_FOR_LETTER[$column->t] ?? [], true)) {
                $this->modify($column, $column->type.' character set utf8mb4 collate utf8mb4_bin');
            }
        }
    }

    public function down(): void
    {
        // Nothing to undo: the columns hold what they held before.
    }

    private function modify(object $column, string $type): void
    {
        $standard = $column->standard === null || $column->standard === 'NULL' ? '' : ' default '.$column->standard;

        DB::statement("alter table `{$column->t}` modify `{$column->c}` {$type} ".($column->empty_allowed === 'YES' ? 'null' : 'not null').$standard);
    }
};
