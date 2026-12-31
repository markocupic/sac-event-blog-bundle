:: Run easy-coding-standard (ecs) via this batch file inside your IDE e.g. PhpStorm (Windows only)
:: Install inside PhpStorm the  "Batch Script Support" plugin
cd..
cd..
cd..
cd..

call ../../../vendor\bin\ecs check src contao --fix --config tools/ecs/config/default.php
call ../../../vendor\bin\ecs check contao/dca --fix --config tools/ecs/config/dca.php

cd tools/ecs/batch/fix
