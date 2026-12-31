<?php

declare(strict_types=1);

// Apache/XAMPP convenience front controller when this repository is placed
// below htdocs as /l. Production domains must point their document root at public/.
$publicFrontController = __DIR__.'/public/index.php';
if (! is_file($publicFrontController)) {
    http_response_code(503);
    exit('Schoolyar public front controller is missing.');
}

require $publicFrontController;
