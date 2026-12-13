<?php

if (PHP_SAPI !== 'cli') {
    exit(1);
}

chdir(__DIR__);
require_once __DIR__.'/scripts/Doctor.php';

exit(IeDoctor::run(
    ! in_array('--preflight', $argv, true),
    in_array('--dev', $argv, true),
    in_array('--build', $argv, true),
));
