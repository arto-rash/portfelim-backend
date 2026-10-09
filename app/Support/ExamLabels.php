<?php

namespace App\Support;

use App\Models\QuestionSet;

/**
 * Localized boilerplate for the exported test/answer-key (section titles, the
 * Name/Date/Score line, "points", "Answer", etc.) so the whole document is in
 * the exam's language – not just the questions.
 *
 * Keyed by the English language name stored on the set (the AI reports the
 * language in English; the dropdown also uses English names). Unknown languages
 * fall back to English. Extend DICT to add more languages.
 */
class ExamLabels
{
    private const DEFAULTS = [
        'name' => 'Name',
        'date' => 'Date',
        'score' => 'Score',
        'total_points' => 'Total points',
        'points_short' => 'pt',
        'part_mcq' => 'Part A – Multiple Choice',
        'part_open' => 'Part B – Open Questions',
        'answer_key' => 'ANSWER KEY',
        'answer' => 'Answer',
        'model_answer' => 'Model answer',
        'match_hint' => 'Write the letter of the matching item in the box',
        'order_hint' => 'Number the items in the correct order (1, 2, 3…)',
        'passage_title' => 'Read the text and answer the questions below',
        'accepted' => 'Also accepted',
        'variant' => 'Variant',
        'sheet_title' => 'Answer sheet',
        'sheet_hint' => 'Fill the circle completely with a dark pen. One mark per question.',
        'sheet_written' => 'Written answers',
        'sheet_class' => 'Class',
        'sheet_page' => 'Page',
        'sheet_digits_hint' => 'Write the number, then mark each digit below it',
        'diff_easy' => 'easy', 'diff_medium' => 'medium', 'diff_hard' => 'hard', 'diff_olympiad' => 'olympiad',
        'bloom_remember' => 'remembering', 'bloom_understand' => 'understanding', 'bloom_apply' => 'applying',
        'bloom_analyze' => 'analyzing', 'bloom_evaluate' => 'evaluating', 'bloom_create' => 'creating',
    ];

    private const DICT = [
        'russian' => [
            'name' => 'Имя', 'date' => 'Дата', 'score' => 'Оценка',
            'total_points' => 'Всего баллов', 'points_short' => 'балл',
            'part_mcq' => 'Часть A – Тестовые вопросы', 'part_open' => 'Часть B – Открытые вопросы',
            'answer_key' => 'ОТВЕТЫ', 'answer' => 'Ответ', 'model_answer' => 'Образец ответа',
            'match_hint' => 'Установите соответствие – впишите нужную букву в поле',
            'order_hint' => 'Укажите правильный порядок (1, 2, 3…)',
            'passage_title' => 'Прочитайте текст и ответьте на вопросы',
            'accepted' => 'Также принимается',
            'variant' => 'Вариант', 'sheet_title' => 'Бланк ответов',
            'sheet_hint' => 'Закрасьте кружок полностью тёмной ручкой. Одна отметка на вопрос.',
            'sheet_written' => 'Письменные ответы', 'sheet_class' => 'Класс', 'sheet_page' => 'Страница',
            'sheet_digits_hint' => 'Впишите число и отметьте каждую цифру под ним',
            'diff_easy' => 'лёгкий', 'diff_medium' => 'средний', 'diff_hard' => 'сложный', 'diff_olympiad' => 'олимпиадный',
            'bloom_remember' => 'запоминание', 'bloom_understand' => 'понимание', 'bloom_apply' => 'применение',
            'bloom_analyze' => 'анализ', 'bloom_evaluate' => 'оценка', 'bloom_create' => 'создание',
        ],
        'azerbaijani' => [
            'name' => 'Ad, Soyad', 'date' => 'Tarix', 'score' => 'Bal',
            'total_points' => 'Ümumi bal', 'points_short' => 'bal',
            'part_mcq' => 'A hissəsi – Test sualları', 'part_open' => 'B hissəsi – Açıq suallar',
            'answer_key' => 'CAVABLAR', 'answer' => 'Cavab', 'model_answer' => 'Nümunə cavab',
            'match_hint' => 'Uyğunluğu qurun – düzgün hərfi xanaya yazın',
            'order_hint' => 'Düzgün ardıcıllığı göstərin (1, 2, 3…)',
            'passage_title' => 'Mətni oxuyun və aşağıdakı suallara cavab verin',
            'accepted' => 'Qəbul olunan digər cavablar',
            'variant' => 'Variant', 'sheet_title' => 'Cavab vərəqi',
            'sheet_hint' => 'Dairəni tünd qələmlə tam doldurun. Hər suala bir işarə.',
            'sheet_written' => 'Yazılı cavablar', 'sheet_class' => 'Sinif', 'sheet_page' => 'Səhifə',
            'sheet_digits_hint' => 'Ədədi yazın, sonra hər rəqəmi altında işarələyin',
            'diff_easy' => 'asan', 'diff_medium' => 'orta', 'diff_hard' => 'çətin', 'diff_olympiad' => 'olimpiada',
            'bloom_remember' => 'yaddasaxlama', 'bloom_understand' => 'anlama', 'bloom_apply' => 'tətbiqetmə',
            'bloom_analyze' => 'analiz', 'bloom_evaluate' => 'qiymətləndirmə', 'bloom_create' => 'yaratma',
        ],
        'turkish' => [
            'name' => 'Ad Soyad', 'date' => 'Tarih', 'score' => 'Puan',
            'total_points' => 'Toplam puan', 'points_short' => 'puan',
            'part_mcq' => 'A Bölümü – Çoktan Seçmeli', 'part_open' => 'B Bölümü – Açık Uçlu Sorular',
            'answer_key' => 'CEVAP ANAHTARI', 'answer' => 'Cevap', 'model_answer' => 'Örnek cevap',
            'match_hint' => 'Eşleştirin – doğru harfi kutuya yazın',
            'order_hint' => 'Doğru sırayı belirtin (1, 2, 3…)',
            'passage_title' => 'Metni okuyun ve aşağıdaki soruları cevaplayın',
            'accepted' => 'Kabul edilen diğer cevaplar',
            'diff_easy' => 'kolay', 'diff_medium' => 'orta', 'diff_hard' => 'zor', 'diff_olympiad' => 'olimpiyat',
            'bloom_remember' => 'hatırlama', 'bloom_understand' => 'anlama', 'bloom_apply' => 'uygulama',
            'bloom_analyze' => 'analiz', 'bloom_evaluate' => 'değerlendirme', 'bloom_create' => 'yaratma',
        ],
        'german' => [
            'name' => 'Name', 'date' => 'Datum', 'score' => 'Punktzahl',
            'total_points' => 'Gesamtpunkte', 'points_short' => 'Pkt',
            'part_mcq' => 'Teil A – Multiple Choice', 'part_open' => 'Teil B – Offene Fragen',
            'answer_key' => 'LÖSUNGEN', 'answer' => 'Antwort', 'model_answer' => 'Musterlösung',
            'match_hint' => 'Ordnen Sie zu – schreiben Sie den passenden Buchstaben in das Feld',
            'order_hint' => 'Nummerieren Sie die Elemente in der richtigen Reihenfolge (1, 2, 3…)',
            'passage_title' => 'Lesen Sie den Text und beantworten Sie die Fragen',
            'accepted' => 'Ebenfalls akzeptiert',
        ],
        'french' => [
            'name' => 'Nom', 'date' => 'Date', 'score' => 'Note',
            'total_points' => 'Total des points', 'points_short' => 'pt',
            'part_mcq' => 'Partie A – Choix multiple', 'part_open' => 'Partie B – Questions ouvertes',
            'answer_key' => 'CORRIGÉ', 'answer' => 'Réponse', 'model_answer' => 'Réponse type',
            'match_hint' => 'Associez – écrivez la bonne lettre dans la case',
            'order_hint' => 'Numérotez les éléments dans le bon ordre (1, 2, 3…)',
            'passage_title' => 'Lisez le texte et répondez aux questions',
            'accepted' => 'Également accepté',
        ],
        'spanish' => [
            'name' => 'Nombre', 'date' => 'Fecha', 'score' => 'Puntuación',
            'total_points' => 'Puntos totales', 'points_short' => 'pt',
            'part_mcq' => 'Parte A – Opción múltiple', 'part_open' => 'Parte B – Preguntas abiertas',
            'answer_key' => 'CLAVE DE RESPUESTAS', 'answer' => 'Respuesta', 'model_answer' => 'Respuesta modelo',
            'match_hint' => 'Relaciona – escribe la letra correcta en la casilla',
            'order_hint' => 'Numera los elementos en el orden correcto (1, 2, 3…)',
            'passage_title' => 'Lee el texto y responde las preguntas',
            'accepted' => 'También se acepta',
        ],
    ];

    /** @return array<string, string> */
    public static function for(QuestionSet $set): array
    {
        $lang = strtolower(trim((string) $set->language));

        return array_merge(self::DEFAULTS, self::DICT[$lang] ?? []);
    }

    /**
     * Compact "bloom · difficulty" line for the answer key,
     * with bloom/difficulty translated when the labels dictionary knows them.
     */
    public static function metaLine(?array $meta, array $t): string
    {
        if (empty($meta)) {
            return '';
        }

        return implode(' · ', array_filter([
            isset($meta['bloom']) ? ($t['bloom_'.$meta['bloom']] ?? $meta['bloom']) : null,
            isset($meta['difficulty']) ? ($t['diff_'.$meta['difficulty']] ?? $meta['difficulty']) : null,
        ]));
    }
}
