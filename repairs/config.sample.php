<?php
/*
 * Open Repair Tickets: settings the app needs before it can start.
 *
 * 1. Save a copy of this file called config.php, in this same folder.
 * 2. Make up a setup code of at least 12 characters and put it below.
 * 3. Open the "setup" page in your browser and type the same code there.
 *
 * The code proves that you are the person who uploaded these files. The
 * setup page then rewrites config.php for you and the code is forgotten.
 */
return [
    'setup_code' => '',

    // Where tickets, photos and settings are kept. Leave this empty and the
    // setup page will suggest a place. It must be OUTSIDE your web folder.
    'data' => '',
];
