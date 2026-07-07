<?php
// Health check / endpoint list.

$config = require __DIR__ . '/../app/bootstrap.php';
cors($config['allowed_origins']);
security_headers();

json_out([
    'ok'   => true,
    'name' => 'Two Wheels Zone API',
    'endpoints' => [
        'GET  /'              => 'this health check',
        'POST /contact.php'   => 'contact-us message (JSON body)',
        'POST /franchise.php' => 'franchise application (JSON body)',
    ],
]);
