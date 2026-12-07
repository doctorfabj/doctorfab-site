<?php
declare(strict_types=1);

// Older address for the Sanctuary sign-up. Kept so pages loaded before the
// change still work; everything is handled by contact-form.php.
const CONTACT_FORM_DEFAULT_TYPE = 'sanctuary';
require __DIR__ . '/contact-form.php';
