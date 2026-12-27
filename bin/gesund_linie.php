<?php
/* Angaben fuer den Healthcheck (bin/healthcheck, gesund.php). */
return array(
    'name' => 'Batterie-Heimspeicher (BMS)',
    'bibliothek' => 'html/bm_lib.php',
    'lage' => 'bm_gesund_lage',
    'takt' => array('cron.01min'),
    'konfig' => array('batteriebms.json' => '.backup.json'),
    'vorher' => function () { bm_nur_lesen(true); $GLOBALS['bm_ohne_protokoll'] = true; },
);
