<?php

declare(strict_types=1);

use App\Models\DigitalProgram;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Removes scripts and other unsafe markup already stored in the welcome message, acknowledgments
 * and sponsors of digital programs, which the public program page prints unescaped.
 * New values are cleaned by the model when they are saved.
 */
return new class extends Migration
{
    public function up(): void
    {
        DB::table('digital_programs')
            ->select(['id', 'welcome_message', 'acknowledgments', 'sponsor_text'])
            ->orderBy('id')
            ->get()
            ->each(function (object $row): void {
                $cleaned = [
                    'welcome_message' => DigitalProgram::cleanRichText($row->welcome_message),
                    'acknowledgments' => DigitalProgram::cleanRichText($row->acknowledgments),
                    'sponsor_text' => DigitalProgram::cleanRichText($row->sponsor_text),
                ];

                $changed = array_filter(
                    $cleaned,
                    fn (?string $value, string $column): bool => $value !== $row->{$column},
                    ARRAY_FILTER_USE_BOTH,
                );

                if ($changed !== []) {
                    DB::table('digital_programs')->where('id', $row->id)->update($changed);
                }
            });
    }

    /**
     * Unsafe markup that was removed is not restored.
     */
    public function down(): void
    {
        //
    }
};
