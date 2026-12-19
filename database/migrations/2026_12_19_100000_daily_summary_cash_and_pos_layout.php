<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

// The owner's daily summary moves to the December 2026 layout: each branch's
// money as Cash and POS (card and transfer are both digital), credit given and
// debt paid back, "vs last week" and the top sellers; no item counts.
//
// Every shop's copy is replaced, customised or not (the platform owner's
// decision, 2026-12-19). The text is frozen here rather than read from
// MessageTemplateSeeder, so re-running this later can never pick up a newer
// default by accident. Data only, query builder only.
return new class extends Migration
{
    private const BODY = "📊 *Daily Summary — {{summary_date}}*\n{{store_name}}\n\n*Sales by branch*\n{{branch_lines}}\n\n*All branches*\n💵 Cash: {{cash_total}}\n💳 POS: {{pos_total}}{{online_total_line}}\n*Total: {{grand_total}}*{{comparison_line}}{{credit_block}}{{top_products_block}}\n\n*Profit*\n• Revenue (excl. VAT): {{revenue}}\n• Cost of goods: {{product_cost}}\n• Net profit: {{net_profit}}{{profit_note}}{{expenses_block}}{{procurement_block}}\n\n_Cash and POS include VAT. POS is card and transfer._\n\n— GadgetPlug";

    public function up(): void
    {
        DB::table('message_templates')
            ->where('key', 'vendor_daily_summary')
            ->update(['body' => self::BODY, 'updated_at' => now()]);
    }

    public function down(): void
    {
        // Not restored: the old copies (and any shop's own wording) are gone,
        // and the old placeholders still render, so nothing breaks either way.
    }
};
