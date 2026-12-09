<?php
/**
 * Självregistrering har flyttat till Administration -> System.
 * Filen finns kvar så att gamla länkar (och äldre installationer som uppdateras) hamnar rätt.
 */
require __DIR__ . '/../../src/bootstrap.php';

Auth::requireAdmin();
redirect('admin/system.php');
