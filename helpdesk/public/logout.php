<?php
require __DIR__ . '/../src/bootstrap.php';

Auth::logout();
flash('success', 'Du är utloggad.');
redirect('login.php');
