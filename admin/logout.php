<?php
require_once __DIR__ . '/../includes/functions.php';

// Uscita solo con il pulsante "Esci" (POST con token di sicurezza): un link o
// un'immagine su un altro sito non può più disconnettere l'admin.
if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    redirect(is_admin_logged_in() ? '/admin/dashboard.php' : '/admin/login.php');
}

csrf_verify();
end_admin_session();

redirect('/admin/login.php');
