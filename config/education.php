<?php

return [
    'base_url' => env('MODE', 'TEST') === 'TEST' ? 'https://sandbox.vtpass.com/api' : 'https://vtpass.com/api',
    'username' => env('VTPASSUSERNAME'),
    'password' => env('VTPASSPASSWORD'),
    'fee' => env('EDUCATIONCHARGE', 0),
];
