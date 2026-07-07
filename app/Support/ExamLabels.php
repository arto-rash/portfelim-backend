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
    ];

    private const DICT = [
        'russian' => [
            'name' => 'Имя', 'date' => 'Дата', 'score' => 'Оценка',
            'total_points' => 'Всего баллов', 'points_short' => 'балл',
            'part_mcq' => 'Часть A – Тестовые вопросы', 'part_open' => 'Часть B – Открытые вопросы',
            'answer_key' => 'ОТВЕТЫ', 'answer' => 'Ответ', 'model_answer' => 'Образец ответа',
        ],
        'azerbaijani' => [
            'name' => 'Ad, Soyad', 'date' => 'Tarix', 'score' => 'Bal',
            'total_points' => 'Ümumi bal', 'points_short' => 'bal',
            'part_mcq' => 'A hissəsi – Test sualları', 'part_open' => 'B hissəsi – Açıq suallar',
            'answer_key' => 'CAVABLAR', 'answer' => 'Cavab', 'model_answer' => 'Nümunə cavab',
        ],
        'turkish' => [
            'name' => 'Ad Soyad', 'date' => 'Tarih', 'score' => 'Puan',
            'total_points' => 'Toplam puan', 'points_short' => 'puan',
            'part_mcq' => 'A Bölümü – Çoktan Seçmeli', 'part_open' => 'B Bölümü – Açık Uçlu Sorular',
            'answer_key' => 'CEVAP ANAHTARI', 'answer' => 'Cevap', 'model_answer' => 'Örnek cevap',
        ],
        'german' => [
            'name' => 'Name', 'date' => 'Datum', 'score' => 'Punktzahl',
            'total_points' => 'Gesamtpunkte', 'points_short' => 'Pkt',
            'part_mcq' => 'Teil A – Multiple Choice', 'part_open' => 'Teil B – Offene Fragen',
            'answer_key' => 'LÖSUNGEN', 'answer' => 'Antwort', 'model_answer' => 'Musterlösung',
        ],
        'french' => [
            'name' => 'Nom', 'date' => 'Date', 'score' => 'Note',
            'total_points' => 'Total des points', 'points_short' => 'pt',
            'part_mcq' => 'Partie A – Choix multiple', 'part_open' => 'Partie B – Questions ouvertes',
            'answer_key' => 'CORRIGÉ', 'answer' => 'Réponse', 'model_answer' => 'Réponse type',
        ],
        'spanish' => [
            'name' => 'Nombre', 'date' => 'Fecha', 'score' => 'Puntuación',
            'total_points' => 'Puntos totales', 'points_short' => 'pt',
            'part_mcq' => 'Parte A – Opción múltiple', 'part_open' => 'Parte B – Preguntas abiertas',
            'answer_key' => 'CLAVE DE RESPUESTAS', 'answer' => 'Respuesta', 'model_answer' => 'Respuesta modelo',
        ],
    ];

    /** @return array<string, string> */
    public static function for(QuestionSet $set): array
    {
        $lang = strtolower(trim((string) $set->language));

        return array_merge(self::DEFAULTS, self::DICT[$lang] ?? []);
    }
}
