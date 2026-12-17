#!/usr/bin/env php
<?php

// A PHAR reads itself, so it can't run from a pipe. Some tools that run PHP in a container,
// such as Lerd, pass files outside the home directory that way.
if (!is_file(__FILE__)) {
    // The constant STDERR doesn't exist in PHP 8.2 when a script comes from a pipe
    file_put_contents('php://stderr', <<<'TEXT'
        PHP received Orchard through a pipe instead of as a file, so it can't start.

        Your "php" command probably runs PHP in a container that can't see the folder Orchard is in.
        Use a PHP that is installed on this computer, for example:

            /usr/bin/php /usr/local/bin/orchard

        More about this: https://github.com/Williamug/orchard/blob/main/docs/installation.md#php-in-a-container

        TEXT);
    exit(1);
}

Phar::mapPhar();

require 'phar://' . __FILE__ . '/.box/bin/check-requirements.php';

$_SERVER['SCRIPT_FILENAME'] = 'phar://' . __FILE__ . '/bin/orchard';
require 'phar://' . __FILE__ . '/bin/orchard';

__HALT_COMPILER();
