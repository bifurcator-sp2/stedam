<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Создаёт стартовый документ «Политика конфиденциальности».
 *
 * Миграция идемпотентна: если документ с таким slug уже есть (включая
 * мягко удалённый), она ничего не меняет и не перезаписывает правки из
 * админки. down() намеренно не удаляет документ по той же причине.
 */
return new class extends Migration
{
    private const SLUG = 'privacy';

    public function up(): void
    {
        DB::transaction(function (): void {
            if (DB::table('documents')->where('slug', self::SLUG)->exists()) {
                return;
            }

            $now = now();

            $documentId = DB::table('documents')->insertGetId([
                'parent_id' => -1,
                'slug' => self::SLUG,
                // Не 0: ModelTree пересчитывает order при сохранении, если он равен 0.
                'order' => 1,
                'created_at' => $now,
                'updated_at' => $now,
            ]);

            DB::table('document_translations')->insert([
                [
                    'document_id' => $documentId,
                    'locale' => 'ru',
                    'title' => 'Политика конфиденциальности',
                    'description' => 'Настоящая Политика конфиденциальности описывает, как платформа STEDAM собирает, использует и защищает вашу информацию, а также правила использования файлов cookie.',
                    'htmltext' => <<<'HTML'
<p><strong>Раздел находится в подготовке.</strong></p>
<p>Действующая Политика конфиденциальности платформы STEDAM ещё не опубликована. Эта страница является технической заглушкой и не содержит условий обработки персональных данных.</p>
<p>По вопросам обработки данных обращайтесь к администрации платформы STEDAM.</p>
HTML,
                    'created_at' => $now,
                    'updated_at' => $now,
                ],
                [
                    'document_id' => $documentId,
                    'locale' => 'en',
                    'title' => 'Privacy Policy',
                    'description' => 'This Privacy Policy describes how the STEDAM platform collects, uses, and protects your information, as well as the rules for using cookies.',
                    'htmltext' => <<<'HTML'
<p><strong>This section is under preparation.</strong></p>
<p>The current Privacy Policy of the STEDAM platform has not been published yet. This page is a technical placeholder and does not contain any terms for the processing of personal data.</p>
<p>For questions about data processing, please contact the STEDAM platform administration.</p>
HTML,
                    'created_at' => $now,
                    'updated_at' => $now,
                ],
            ]);
        });
    }

    public function down(): void
    {
        // Не удаляем: документ мог быть отредактирован. Схема удаляется
        // миграциями таблиц documents / document_translations.
    }
};
