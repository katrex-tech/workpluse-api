<?php
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }
$config = require __DIR__ . '/../config/config.php';
require_once __DIR__ . '/../config/compreface_service.php';
$config['environment'] = 'production';
$result = (new CompreFaceService($config))->readiness();
echo $result, PHP_EOL;
exit($result === 'READY' ? 0 : 1);
