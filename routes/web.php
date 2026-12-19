<?php

require __DIR__.'/development/admin.php';
require __DIR__.'/portal/auth.php';
require __DIR__.'/portal/account.php';
require __DIR__.'/portal/support.php';
require __DIR__.'/portal/operations.php';
require __DIR__.'/portal/notifications.php';
require __DIR__.'/portal/messages.php';
require __DIR__.'/portal/odcs/design.php';
require __DIR__.'/portal/creative-space.php';
require __DIR__.'/portal/forms.php';
require __DIR__.'/portal/odcs/production.php';
require __DIR__.'/portal/retail.php';
// Fixture routes retain their separate testing-only gate.
require __DIR__.'/fixtures/auth.php';
require __DIR__.'/fixtures/communication.php';
require __DIR__.'/fixtures/support.php';
require __DIR__.'/fixtures/odcs/design.php';
require __DIR__.'/fixtures/odcs/video.php';
require __DIR__.'/fixtures/odcs/photo.php';
require __DIR__.'/fixtures/odcs/production.php';
require __DIR__.'/fixtures/creative-space.php';
require __DIR__.'/fixtures/retail.php';
require __DIR__.'/fixtures/forms.php';
