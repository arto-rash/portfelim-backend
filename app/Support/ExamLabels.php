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
        'passage_one' => 'Question :n refers to this text.',
        'passage_range' => 'Questions :from–:to refer to this text.',
        'accepted' => 'Also accepted',
        'variant' => 'Variant',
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
            'passage_one' => 'Вопрос :n относится к этому тексту.',
            'passage_range' => 'Вопросы :from–:to относятся к этому тексту.',
            'accepted' => 'Также принимается',
            'variant' => 'Вариант',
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
            'passage_one' => ':n_ord sual bu mətnə aiddir.',
            'passage_range' => ':from–:to_ord suallar bu mətnə aiddir.',
            'accepted' => 'Qəbul olunan digər cavablar',
            'variant' => 'Variant',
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
            'passage_one' => ':n. soru bu metne göre cevaplanacaktır.',
            'passage_range' => ':from–:to. sorular bu metne göre cevaplanacaktır.',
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
            'passage_one' => 'Frage :n bezieht sich auf diesen Text.',
            'passage_range' => 'Die Fragen :from–:to beziehen sich auf diesen Text.',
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
            'passage_one' => 'La question :n porte sur ce texte.',
            'passage_range' => 'Les questions :from à :to portent sur ce texte.',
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
            'passage_one' => 'La pregunta :n se refiere a este texto.',
            'passage_range' => 'Las preguntas :from–:to se refieren a este texto.',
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
     * "10–13-cü suallar bu mətnə aiddir." — which questions a reading text
     * belongs to, numbered as printed (1-based).
     */
    public static function passageRange(array $t, int $from, int $to): string
    {
        $line = $from === $to ? $t['passage_one'] : $t['passage_range'];

        return strtr($line, [
            ':n_ord' => self::azOrdinal($from), ':to_ord' => self::azOrdinal($to),
            ':from' => (string) $from, ':to' => (string) $to, ':n' => (string) $from,
        ]);
    }

    /**
     * An Azerbaijani ordinal in digits, its suffix following the vowel of the
     * number's last spoken word: 1-ci, 3-cü, 6-cı, 9-cu, 10-cu, 40-cı, 100-cü.
     */
    public static function azOrdinal(int $n): string
    {
        $units = ['cı', 'ci', 'ci', 'cü', 'cü', 'ci', 'cı', 'ci', 'ci', 'cu'];
        $tens = [1 => 'cu', 'ci', 'cu', 'cı', 'ci', 'cı', 'ci', 'ci', 'cı'];
        $suffix = match (true) {
            $n % 10 !== 0 || $n === 0 => $units[abs($n) % 10],
            $n % 100 !== 0 => $tens[intdiv(abs($n) % 100, 10)],
            $n % 1000 !== 0 => 'cü',
            default => 'ci',
        };

        return $n.'-'.$suffix;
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
