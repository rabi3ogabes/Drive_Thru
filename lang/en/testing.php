<?php

declare(strict_types=1);

return [
    'tag' => 'TEST',
    'ribbon' => 'Test mode is on · a test order every :minutes minutes · tagged TEST',
    'guest_fallback' => 'Guest',
    'guest_prefix' => 'Test ·',
    'guests' => ['Noora', 'Faisal', 'Mariam', 'Khalid', 'Aisha', 'Omar', 'Hessa', 'Jassim', 'Latifa', 'Hamad', 'Sara', 'Ali'],
    'actions' => [
        'start' => 'Start test mode',
        'start_heading' => 'Start test mode for :restaurant',
        'start_description' => 'Every :minutes minutes while the branch is open, a test guest places an order that runs through the whole flow to pickup and counts in the day, tagged TEST. Nothing is sent to anyone. Switching it off deletes all test data.',
        'start_submit' => 'Start',
        'stop' => 'Stop test mode',
        'stop_heading' => 'Stop test mode and delete test data?',
        'stop_description' => 'This deletes :orders test orders and :guests test guests with everything they produced (payments, history, loyalty, ratings). Real orders and guests are not touched. This cannot be undone.',
        'stop_submit' => 'Stop and delete',
    ],
    'fields' => [
        'branch' => 'Branch',
    ],
    'notifications' => [
        'started' => 'Test mode is on. The first test order arrives within a minute.',
        'stopped' => 'Test mode is off. :orders test orders were deleted.',
    ],
    'errors' => [
        'no_drive_thru' => 'Test mode places Drive-Thru orders: switch the Drive-Thru service on for this client first.',
        'branch' => 'Choose a branch of this restaurant.',
        'no_products' => 'Add at least one available menu item before starting test mode.',
    ],
];
