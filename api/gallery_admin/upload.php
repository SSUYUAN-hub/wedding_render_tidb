<?php
require dirname(__DIR__,2).'/includes/gallery/upload.php';
// GA46: the browser sends the original plus its WebP preview, medium and thumbnail; the photo is ready on return.
gallery_api(function(){
    gallery_admin();gallery_post();set_time_limit(180);
    gallery_json(gallery_direct_upload());
});
