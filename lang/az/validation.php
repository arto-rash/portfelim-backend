<?php

return [

    /*
    |--------------------------------------------------------------------------
    | Validation Language Lines
    |--------------------------------------------------------------------------
    |
    | The following language lines contain the default error messages used by
    | the validator class. Some of these rules have multiple versions such
    | as the size rules. Feel free to tweak each of these messages here.
    |
    */

    'accepted' => ':attribute sahəsi qəbul edilməlidir.',
    'accepted_if' => ':other :value olduqda :attribute sahəsi qəbul edilməlidir.',
    'active_url' => ':attribute sahəsi düzgün URL olmalıdır.',
    'after' => ':attribute sahəsi :date tarixindən sonrakı bir tarix olmalıdır.',
    'after_or_equal' => ':attribute sahəsi :date tarixinə bərabər və ya ondan sonrakı bir tarix olmalıdır.',
    'alpha' => ':attribute sahəsi yalnız hərflərdən ibarət olmalıdır.',
    'alpha_dash' => ':attribute sahəsi yalnız hərflər, rəqəmlər, defislər və alt xətlərdən ibarət olmalıdır.',
    'alpha_num' => ':attribute sahəsi yalnız hərflər və rəqəmlərdən ibarət olmalıdır.',
    'any_of' => ':attribute sahəsi yanlışdır.',
    'array' => ':attribute sahəsi massiv olmalıdır.',
    'ascii' => ':attribute sahəsi yalnız tək baytlıq hərf-rəqəm simvolları və işarələrdən ibarət olmalıdır.',
    'before' => ':attribute sahəsi :date tarixindən əvvəlki bir tarix olmalıdır.',
    'before_or_equal' => ':attribute sahəsi :date tarixinə bərabər və ya ondan əvvəlki bir tarix olmalıdır.',
    'between' => [
        'array' => ':attribute sahəsində :min ilə :max arasında element olmalıdır.',
        'file' => ':attribute sahəsi :min ilə :max kilobayt arasında olmalıdır.',
        'numeric' => ':attribute sahəsi :min ilə :max arasında olmalıdır.',
        'string' => ':attribute sahəsi :min ilə :max simvol arasında olmalıdır.',
    ],
    'boolean' => ':attribute sahəsi true və ya false olmalıdır.',
    'can' => ':attribute sahəsi icazəsiz dəyər ehtiva edir.',
    'confirmed' => ':attribute sahəsinin təsdiqi uyğun gəlmir.',
    'contains' => ':attribute sahəsində tələb olunan dəyər çatışmır.',
    'current_password' => 'Parol yanlışdır.',
    'date' => ':attribute sahəsi düzgün tarix olmalıdır.',
    'date_equals' => ':attribute sahəsi :date tarixinə bərabər olmalıdır.',
    'date_format' => ':attribute sahəsi :format formatına uyğun olmalıdır.',
    'decimal' => ':attribute sahəsində :decimal onluq rəqəm olmalıdır.',
    'declined' => ':attribute sahəsi rədd edilməlidir.',
    'declined_if' => ':other :value olduqda :attribute sahəsi rədd edilməlidir.',
    'different' => ':attribute və :other sahələri fərqli olmalıdır.',
    'digits' => ':attribute sahəsi :digits rəqəmdən ibarət olmalıdır.',
    'digits_between' => ':attribute sahəsi :min ilə :max rəqəm arasında olmalıdır.',
    'dimensions' => ':attribute sahəsinin şəkil ölçüləri yanlışdır.',
    'distinct' => ':attribute sahəsində təkrarlanan dəyər var.',
    'doesnt_contain' => ':attribute sahəsi aşağıdakılardan heç birini ehtiva etməməlidir: :values.',
    'doesnt_end_with' => ':attribute sahəsi aşağıdakılardan biri ilə bitməməlidir: :values.',
    'doesnt_start_with' => ':attribute sahəsi aşağıdakılardan biri ilə başlamamalıdır: :values.',
    'email' => ':attribute sahəsi düzgün e-poçt ünvanı olmalıdır.',
    'encoding' => ':attribute sahəsi :encoding ilə kodlaşdırılmalıdır.',
    'ends_with' => ':attribute sahəsi aşağıdakılardan biri ilə bitməlidir: :values.',
    'enum' => 'Seçilmiş :attribute yanlışdır.',
    'exists' => 'Seçilmiş :attribute yanlışdır.',
    'extensions' => ':attribute sahəsi aşağıdakı genişlənmələrdən birinə malik olmalıdır: :values.',
    'file' => ':attribute sahəsi fayl olmalıdır.',
    'filled' => ':attribute sahəsinin dəyəri olmalıdır.',
    'gt' => [
        'array' => ':attribute sahəsində :value-dən çox element olmalıdır.',
        'file' => ':attribute sahəsi :value kilobaytdan böyük olmalıdır.',
        'numeric' => ':attribute sahəsi :value-dən böyük olmalıdır.',
        'string' => ':attribute sahəsi :value simvoldan çox olmalıdır.',
    ],
    'gte' => [
        'array' => ':attribute sahəsində :value və ya daha çox element olmalıdır.',
        'file' => ':attribute sahəsi :value kilobayta bərabər və ya ondan böyük olmalıdır.',
        'numeric' => ':attribute sahəsi :value-yə bərabər və ya ondan böyük olmalıdır.',
        'string' => ':attribute sahəsi :value simvola bərabər və ya ondan çox olmalıdır.',
    ],
    'hex_color' => ':attribute sahəsi düzgün onaltılıq rəng olmalıdır.',
    'image' => ':attribute sahəsi şəkil olmalıdır.',
    'in' => 'Seçilmiş :attribute yanlışdır.',
    'in_array' => ':attribute sahəsi :other içində mövcud olmalıdır.',
    'in_array_keys' => ':attribute sahəsində aşağıdakı açarlardan ən azı biri olmalıdır: :values.',
    'integer' => ':attribute sahəsi tam ədəd olmalıdır.',
    'ip' => ':attribute sahəsi düzgün IP ünvanı olmalıdır.',
    'ipv4' => ':attribute sahəsi düzgün IPv4 ünvanı olmalıdır.',
    'ipv6' => ':attribute sahəsi düzgün IPv6 ünvanı olmalıdır.',
    'json' => ':attribute sahəsi düzgün JSON sətri olmalıdır.',
    'list' => ':attribute sahəsi siyahı olmalıdır.',
    'lowercase' => ':attribute sahəsi kiçik hərflərlə olmalıdır.',
    'lt' => [
        'array' => ':attribute sahəsində :value-dən az element olmalıdır.',
        'file' => ':attribute sahəsi :value kilobaytdan kiçik olmalıdır.',
        'numeric' => ':attribute sahəsi :value-dən kiçik olmalıdır.',
        'string' => ':attribute sahəsi :value simvoldan az olmalıdır.',
    ],
    'lte' => [
        'array' => ':attribute sahəsində :value-dən çox element olmamalıdır.',
        'file' => ':attribute sahəsi :value kilobayta bərabər və ya ondan kiçik olmalıdır.',
        'numeric' => ':attribute sahəsi :value-yə bərabər və ya ondan kiçik olmalıdır.',
        'string' => ':attribute sahəsi :value simvola bərabər və ya ondan az olmalıdır.',
    ],
    'mac_address' => ':attribute sahəsi düzgün MAC ünvanı olmalıdır.',
    'max' => [
        'array' => ':attribute sahəsində :max-dən çox element olmamalıdır.',
        'file' => ':attribute sahəsi :max kilobaytdan böyük olmamalıdır.',
        'numeric' => ':attribute sahəsi :max-dən böyük olmamalıdır.',
        'string' => ':attribute sahəsi :max simvoldan çox olmamalıdır.',
    ],
    'max_digits' => ':attribute sahəsində :max-dən çox rəqəm olmamalıdır.',
    'mimes' => ':attribute sahəsi aşağıdakı tipdə fayl olmalıdır: :values.',
    'mimetypes' => ':attribute sahəsi aşağıdakı tipdə fayl olmalıdır: :values.',
    'min' => [
        'array' => ':attribute sahəsində ən azı :min element olmalıdır.',
        'file' => ':attribute sahəsi ən azı :min kilobayt olmalıdır.',
        'numeric' => ':attribute sahəsi ən azı :min olmalıdır.',
        'string' => ':attribute sahəsi ən azı :min simvol olmalıdır.',
    ],
    'min_digits' => ':attribute sahəsində ən azı :min rəqəm olmalıdır.',
    'missing' => ':attribute sahəsi olmamalıdır.',
    'missing_if' => ':other :value olduqda :attribute sahəsi olmamalıdır.',
    'missing_unless' => ':other :value olmadıqda :attribute sahəsi olmamalıdır.',
    'missing_with' => ':values mövcud olduqda :attribute sahəsi olmamalıdır.',
    'missing_with_all' => ':values mövcud olduqda :attribute sahəsi olmamalıdır.',
    'multiple_of' => ':attribute sahəsi :value-nin qatı olmalıdır.',
    'not_in' => 'Seçilmiş :attribute yanlışdır.',
    'not_regex' => ':attribute sahəsinin formatı yanlışdır.',
    'numeric' => ':attribute sahəsi rəqəm olmalıdır.',
    'password' => [
        'letters' => ':attribute sahəsində ən azı bir hərf olmalıdır.',
        'mixed' => ':attribute sahəsində ən azı bir böyük və bir kiçik hərf olmalıdır.',
        'numbers' => ':attribute sahəsində ən azı bir rəqəm olmalıdır.',
        'symbols' => ':attribute sahəsində ən azı bir simvol olmalıdır.',
        'uncompromised' => 'Verilmiş :attribute məlumat sızmasında görünüb. Lütfən başqa :attribute seçin.',
    ],
    'present' => ':attribute sahəsi mövcud olmalıdır.',
    'present_if' => ':other :value olduqda :attribute sahəsi mövcud olmalıdır.',
    'present_unless' => ':other :value olmadıqda :attribute sahəsi mövcud olmalıdır.',
    'present_with' => ':values mövcud olduqda :attribute sahəsi mövcud olmalıdır.',
    'present_with_all' => ':values mövcud olduqda :attribute sahəsi mövcud olmalıdır.',
    'prohibited' => ':attribute sahəsi qadağandır.',
    'prohibited_if' => ':other :value olduqda :attribute sahəsi qadağandır.',
    'prohibited_if_accepted' => ':other qəbul edildikdə :attribute sahəsi qadağandır.',
    'prohibited_if_declined' => ':other rədd edildikdə :attribute sahəsi qadağandır.',
    'prohibited_unless' => ':other :values içində olmadıqda :attribute sahəsi qadağandır.',
    'prohibits' => ':attribute sahəsi :other-in mövcud olmasını qadağan edir.',
    'regex' => ':attribute sahəsinin formatı yanlışdır.',
    'required' => ':attribute sahəsi tələb olunur.',
    'required_array_keys' => ':attribute sahəsində aşağıdakılar üçün qeydlər olmalıdır: :values.',
    'required_if' => ':other :value olduqda :attribute sahəsi tələb olunur.',
    'required_if_accepted' => ':other qəbul edildikdə :attribute sahəsi tələb olunur.',
    'required_if_declined' => ':other rədd edildikdə :attribute sahəsi tələb olunur.',
    'required_unless' => ':other :values içində olmadıqda :attribute sahəsi tələb olunur.',
    'required_with' => ':values mövcud olduqda :attribute sahəsi tələb olunur.',
    'required_with_all' => ':values mövcud olduqda :attribute sahəsi tələb olunur.',
    'required_without' => ':values mövcud olmadıqda :attribute sahəsi tələb olunur.',
    'required_without_all' => ':values heç biri mövcud olmadıqda :attribute sahəsi tələb olunur.',
    'same' => ':attribute sahəsi :other ilə uyğun olmalıdır.',
    'size' => [
        'array' => ':attribute sahəsində :size element olmalıdır.',
        'file' => ':attribute sahəsi :size kilobayt olmalıdır.',
        'numeric' => ':attribute sahəsi :size olmalıdır.',
        'string' => ':attribute sahəsi :size simvol olmalıdır.',
    ],
    'starts_with' => ':attribute sahəsi aşağıdakılardan biri ilə başlamalıdır: :values.',
    'string' => ':attribute sahəsi sətir olmalıdır.',
    'timezone' => ':attribute sahəsi düzgün saat qurşağı olmalıdır.',
    'unique' => ':attribute artıq götürülüb.',
    'uploaded' => ':attribute yüklənə bilmədi.',
    'uppercase' => ':attribute sahəsi böyük hərflərlə olmalıdır.',
    'url' => ':attribute sahəsi düzgün URL olmalıdır.',
    'ulid' => ':attribute sahəsi düzgün ULID olmalıdır.',
    'uuid' => ':attribute sahəsi düzgün UUID olmalıdır.',

    /*
    |--------------------------------------------------------------------------
    | Custom Validation Language Lines
    |--------------------------------------------------------------------------
    |
    | Here you may specify custom validation messages for attributes using the
    | convention "attribute.rule" to name the lines. This makes it quick to
    | specify a specific custom language line for a given attribute rule.
    |
    */

    'custom' => [
        'attribute-name' => [
            'rule-name' => 'custom-message',
        ],
    ],

    /*
    |--------------------------------------------------------------------------
    | Custom Validation Attributes
    |--------------------------------------------------------------------------
    |
    | The following language lines are used to swap our attribute placeholder
    | with something more reader friendly such as "E-Mail Address" instead
    | of "email". This simply helps us make our message more expressive.
    |
    */

    'attributes' => [
        'name' => 'ad',
        'email' => 'e-poçt',
        'password' => 'parol',
        'current_password' => 'cari parol',
        'school' => 'məktəb',
        'title' => 'başlıq',
        'language' => 'dil',
    ],

];
