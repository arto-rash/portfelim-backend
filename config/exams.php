<?php

/*
|--------------------------------------------------------------------------
| Standardized exams a test can be written for
|--------------------------------------------------------------------------
|
| Picked in the "Fənn" dropdown of the exam builder (the İmtahanlar group)
| and stored as question_sets.exam. The slug is the contract with the
| frontend's EXAMS list; slugs follow config/teaching.php program_groups
| where one exists (SAT is split in two because its sections share
| nothing).
|
| Per exam:
|   name      – how the model is told which exam this is.
|   local     – an Azerbaijani (DİM) exam: real Azerbaijani exam questions
|               from the ExemplarBank may be attached as style references.
|               International exams never get them.
|   grade     – the school grade the exam belongs to, used only to pick
|               exemplars.
|   language  – the language the exam is always written in (null = the
|               teacher's choice). The form pre-sets it; it stays editable.
|   options   – how many choices a multiple-choice question has, when the
|               exam fixes it. Null keeps the generator's default.
|   mcq       – how this exam's multiple-choice items look, replacing the
|               generic "exactly 4 options" brief. Optional.
|   format    – what real items of this exam look like. Kept to what the
|               exam publicly documents: no invented question counts.
|
| Old sets that stored "SAT" as their curriculum keep working: curriculum
| is a free string the prompt still repeats when no exam is set.
*/

// Shared by the four admission groups: one exam, four subject sets.
$admission = [
    'Written in the style of the State Examination Centre (DİM) admission exam (second stage, by subject group), at full grade 5–11 curriculum depth.',
    'Closed questions are multiple choice with exactly 5 options labelled A–E, one correct; distractors are the results of typical mistakes.',
    'DİM also uses open coded questions whose answer is a short number or word the student writes in: use "fill_blank" for these when the mix asks for them.',
    'Items are competitive: multi-step, exact, solvable without a calculator, and spread across the whole subject rather than one lesson.',
];

return [
    'buraxilis-9' => [
        'name' => 'Azerbaijani school-leaving exam after grade 9 (DİM Buraxılış imtahanı, 9th grade)',
        'local' => true,
        'grade' => 9,
        'language' => null,
        'options' => 5,
        'format' => [
            'Written in the style of the State Examination Centre (DİM): Azerbaijani school curriculum up to grade 9.',
            'Closed questions are multiple choice with exactly 5 options labelled A–E, one correct.',
            'DİM also uses open questions: coded ones whose answer is a short number or word the student writes in, and a few that need a written solution or short written answer. Use "fill_blank" for the coded kind and "open" for written solutions when the mix asks for them.',
            'Language papers build several questions on one short text; mathematics items are compact, exact and computable without a calculator.',
        ],
    ],

    'buraxilis-11' => [
        'name' => 'Azerbaijani school-leaving exam after grade 11 (DİM Buraxılış imtahanı, 11th grade) – also the first stage of university admission',
        'local' => true,
        'grade' => 11,
        'language' => null,
        'options' => 5,
        'format' => [
            'Written in the style of the State Examination Centre (DİM): full secondary-school curriculum up to grade 11.',
            'Closed questions are multiple choice with exactly 5 options labelled A–E, one correct.',
            'DİM also uses open questions: coded ones whose answer is a short number or word the student writes in, and some that need a written solution or short written answer. Use "fill_blank" for the coded kind and "open" for written solutions when the mix asks for them.',
            'Language papers (Azerbaijani, foreign language) build several questions on one reading text; mathematics items are exact and computable without a calculator.',
        ],
    ],

    'qebul-1' => [
        'name' => 'Azerbaijani university admission exam, group I (DİM Qəbul imtahanı, I qrup: mathematics, physics, chemistry / informatics)',
        'local' => true,
        'grade' => 11,
        'language' => null,
        'options' => 5,
        'format' => $admission,
    ],

    'qebul-2' => [
        'name' => 'Azerbaijani university admission exam, group II (DİM Qəbul imtahanı, II qrup: mathematics, geography, history)',
        'local' => true,
        'grade' => 11,
        'language' => null,
        'options' => 5,
        'format' => $admission,
    ],

    'qebul-3' => [
        'name' => 'Azerbaijani university admission exam, group III (DİM Qəbul imtahanı, III qrup: Azerbaijani language, history, literature / geography)',
        'local' => true,
        'grade' => 11,
        'language' => null,
        'options' => 5,
        'format' => $admission,
    ],

    'qebul-4' => [
        'name' => 'Azerbaijani university admission exam, group IV (DİM Qəbul imtahanı, IV qrup: biology, chemistry, physics)',
        'local' => true,
        'grade' => 11,
        'language' => null,
        'options' => 5,
        'format' => $admission,
    ],

    'miq' => [
        'name' => 'Azerbaijani teacher recruitment exam (MİQ – müəllimlərin işə qəbulu)',
        'local' => true,
        'grade' => null,
        'language' => null,
        'options' => 5,
        'format' => [
            'The candidates are teachers, not pupils: questions check the subject itself at and above school-curriculum depth.',
            'Mix in questions on teaching that subject: methodology, the national curriculum\'s content standards, lesson planning, assessment (formative/summative) and typical pupil difficulties – often as a short classroom situation with "what should the teacher do".',
            'Closed questions are multiple choice with 5 options labelled A–E, one correct, in the DİM style.',
        ],
    ],

    'ielts' => [
        'name' => 'IELTS Academic (Reading and Writing)',
        'local' => false,
        'grade' => null,
        'language' => 'English',
        'options' => null,
        'mcq' => 'multiple-choice ("mcq": usually 4 options A–D, one correct. IELTS True / False / Not Given and Yes / No / Not Given items are also "mcq", with exactly those three options in that order)',
        'format' => [
            'Reading uses long academic texts (from books, journals, magazines, newspapers) written for a non-specialist reader. Every reading question must be answerable from the text alone: use the reading block when it is on; otherwise give each question its own short academic excerpt in the prompt.',
            'Reading task types: multiple choice; identifying information (True / False / Not Given); identifying the writer\'s views (Yes / No / Not Given); matching headings to paragraphs; matching information or features; sentence, summary, note, table or flow-chart completion with words taken from the text (state the word limit, e.g. "NO MORE THAN TWO WORDS"); short-answer questions.',
            'Map them onto the requested types: completion and short-answer → "fill_blank" (the exact words from the text, with "accept" variants); matching headings/features → "matching"; T/F/NG and Y/N/NG → "mcq" as described.',
            'Writing ("open" questions): Task 1 asks the candidate to summarise, describe or explain a graph, table, chart, diagram or process in at least 150 words; Task 2 is an essay responding to a point of view, argument or problem in at least 250 words. The model answer is marking guidance against the four criteria: Task Achievement/Response, Coherence and Cohesion, Lexical Resource, Grammatical Range and Accuracy.',
            'There is no audio, so never write Listening or Speaking questions.',
        ],
    ],

    'toefl' => [
        'name' => 'TOEFL iBT (Reading and Writing)',
        'local' => false,
        'grade' => null,
        'language' => 'English',
        'options' => 4,
        'format' => [
            'Academic English at university-entry level; reading texts are on academic topics (science, history, social science, the arts) or everyday campus and life situations (notices, emails, schedules, announcements).',
            'Reading items: completing missing letters of words in a short academic paragraph (→ "fill_blank", one word per blank); questions on short everyday texts; and questions on an academic passage – factual information, negative factual ("which is NOT mentioned"), vocabulary in context, inference, rhetorical purpose, reference, and main idea. Multiple choice has 4 options.',
            'Writing items: building a grammatical sentence from scrambled words or phrases (→ "ordering", items in the correct final order); writing an email for a given everyday situation; and a post for an academic discussion, answering a professor\'s question while responding to two classmates (both → "open", with a short model answer and what a high score needs).',
            'There is no audio, so never write Listening or Speaking questions.',
        ],
    ],

    'sat-math' => [
        'name' => 'Digital SAT – Math section',
        'local' => false,
        'grade' => null,
        'language' => 'English',
        'options' => 4,
        'format' => [
            'Content domains: Algebra (linear equations, inequalities, systems, linear functions); Advanced Math (quadratics, polynomials, exponentials, nonlinear equations and functions); Problem-Solving and Data Analysis (ratios, rates, percentages, units, statistics, probability, data in tables and graphs); Geometry and Trigonometry (area, volume, lines and angles, triangles, right-triangle trigonometry, circles).',
            'About three quarters of the items are multiple choice with exactly 4 options (A–D). The rest are student-produced responses: the student writes a number. Write those as "fill_blank" with a numeric answer and list equivalent forms in "accept" (e.g. 3/4, .75, 0.75); answers are positive or negative numbers, no units.',
            'Many items are short real-world contexts; a calculator is allowed for every question, so numbers can be realistic.',
        ],
    ],

    'sat-rw' => [
        'name' => 'Digital SAT – Reading and Writing section',
        'local' => false,
        'grade' => null,
        'language' => 'English',
        'options' => 4,
        'format' => [
            'Every item is ONE short passage (or a pair of short passages) of roughly 25–150 words followed by ONE multiple-choice question with exactly 4 options (A–D). Put the passage in the question\'s prompt; leave "passage" empty unless the reading block is on.',
            'Passages cover literature, history/social studies, the humanities and science.',
            'Question styles by domain: Craft and Structure (words in context – "most logical and precise word", text structure and purpose, cross-text connections); Information and Ideas (central ideas and details, command of evidence – textual or from a table/graph, inferences – completing the text logically); Standard English Conventions (boundaries – punctuation between clauses, form, structure and sense – verb tense, agreement); Expression of Ideas (transitions, rhetorical synthesis from a student\'s bulleted notes).',
            'Prefer "mcq"; the Reading and Writing section has no other answer format.',
        ],
    ],

    'gre' => [
        'name' => 'GRE General Test (Verbal Reasoning and Quantitative Reasoning, with the Analytical Writing issue task)',
        'local' => false,
        'grade' => null,
        'language' => 'English',
        'options' => null,
        'mcq' => 'multiple-choice ("mcq": one correct option. Quantitative Comparison items have exactly these 4 options in this order: "Quantity A is greater.", "Quantity B is greater.", "The two quantities are equal.", "The relationship cannot be determined from the information given."; other quantitative and single-blank text-completion items have 5 options; reading comprehension items have 5 options)',
        'format' => [
            'Graduate-level reasoning, not curriculum recall.',
            'Verbal: reading comprehension on short or medium academic passages (main idea, inference, author\'s attitude, function of a sentence); text completion – a short passage with a blank and a precise, sophisticated vocabulary choice. Do not write "select two" (sentence equivalence) or multi-blank items: one correct answer per question.',
            'Quantitative: arithmetic, algebra, geometry and data analysis at roughly high-school level, made hard by reasoning rather than heavy computation. Use Quantitative Comparison (Quantity A vs Quantity B, with any shared information stated above them), ordinary 5-option multiple choice, and numeric entry (→ "fill_blank" with a number; "accept" lists equivalent forms).',
            'Analytical Writing ("open"): "Analyze an Issue" – a short claim plus specific instructions on how to respond; the model answer is marking guidance.',
        ],
    ],

    'olimpiada' => [
        'name' => 'Subject olympiad (school olympiad, regional / national round style)',
        'local' => true,
        'grade' => null,
        'language' => null,
        'options' => null,
        'format' => [
            'Olympiad problems, not textbook exercises: non-routine, multi-step, demanding insight and a combination of ideas; never a direct formula substitution.',
            'Stay within what a strong pupil of the subject can know, but go beyond the standard lesson.',
            'Open questions ask for a full justification or proof; the model answer gives the key steps and how marks are split. Closed questions have tempting distractors built from plausible faulty reasoning.',
        ],
    ],
];
