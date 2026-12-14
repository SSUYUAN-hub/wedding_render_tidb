<?php
require dirname(__DIR__).'/includes/gallery/auth.php';
$member=gallery_member_page();
require dirname(__DIR__).'/includes/gallery/'.(isset($_GET['album'])?'album-page.php':'entry-page.php');
