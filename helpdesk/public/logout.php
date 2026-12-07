<?php
require __DIR__ . '/../src/bootstrap.php';

Auth::logout();
flash('success', t('Du är utloggad.'));
redirect('login.php');
