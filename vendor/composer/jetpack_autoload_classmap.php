<?php
// Points the Jetpack autoloader's plugin-root lookup at the real manifest.
return require dirname( __DIR__, 2 ) . '/dependencies/vendor/composer/jetpack_autoload_classmap.php';
