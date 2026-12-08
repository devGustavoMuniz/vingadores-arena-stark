<?php

// Só as regras usadas nos formulários da loja e da conta; o resto cai no
// fallback em inglês (APP_FALLBACK_LOCALE=en).
return [
    'confirmed' => 'A confirmação de :attribute não confere.',
    'email' => 'Informe um :attribute válido.',
    'lowercase' => 'O :attribute deve estar em letras minúsculas.',
    'max' => [
        'string' => 'O :attribute deve ter no máximo :max caracteres.',
    ],
    'min' => [
        'string' => 'A :attribute deve ter pelo menos :min caracteres.',
    ],
    'required' => 'Preencha o campo :attribute.',
    'string' => 'O :attribute deve ser um texto.',
    'unique' => 'Este :attribute já está em uso.',
    'current_password' => 'A senha atual está incorreta.',

    'attributes' => [
        'email' => 'e-mail',
        'password' => 'senha',
        'name' => 'nome',
    ],
];
