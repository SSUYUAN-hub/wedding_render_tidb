<?php
if(PHP_SAPI!=='cli'||getenv('GA2_ISOLATED_TEST')!=='yes'||getenv('DB_HOST')!=='127.0.0.1'||getenv('DB_NAME')!=='wedding_demo')exit(2);
require dirname(__DIR__).'/includes/gallery/worker.php';
putenv('GALLERY_UPLOAD_ENABLED=true');
$db=getDB();$count=0;
function job_check(bool $value,string $label): void {global $count;if(!$value)throw new RuntimeException($label);$count++;echo "PASS $label\n";}
$id='9c999999-9999-4999-8999-999999999991';$album='9c999999-9999-4999-8999-999999999992';
$db->prepare("INSERT INTO gallery_jobs(id,wedding_id,album_id,kind,payload,status,created_by) VALUES(?,1,?,'upload','{}','queued',1)")->execute([$id,$album]);
$first=gallery_claim_job($db);job_check($first['id']===$id&&strlen($first['lease_token'])===64,'queued work receives an exclusive lease');
job_check(gallery_claim_job($db)===null,'unexpired running work cannot be claimed twice');
$db->prepare('UPDATE gallery_jobs SET lease_until=DATE_SUB(UTC_TIMESTAMP(),INTERVAL 1 SECOND) WHERE id=?')->execute([$id]);
$second=gallery_claim_job($db);job_check($second['id']===$id&&$second['lease_token']!==$first['lease_token'],'expired lease can be recovered with a new token');
$rejected=false;try{gallery_job_lease($db,$first);}catch(AppException $e){$rejected=$e->category==='GALLERY_LEASE';}job_check($rejected,'old worker token cannot update recovered work');
gallery_job_lease($db,$second);job_check(true,'current worker can renew the lease');
$db->prepare("UPDATE gallery_jobs SET attempts=3,lease_until=DATE_SUB(UTC_TIMESTAMP(),INTERVAL 1 SECOND) WHERE id=?")->execute([$id]);
job_check(gallery_claim_job($db)===null,'retry limit prevents infinite recovery');
$row=$db->query("SELECT status,last_error FROM gallery_jobs WHERE id='$id'")->fetch();job_check($row['status']==='failed'&&$row['last_error']==='RETRY_LIMIT','exhausted work remains visible as failed');
$db->prepare("UPDATE gallery_jobs SET status='receiving',updated_at=DATE_SUB(UTC_TIMESTAMP(),INTERVAL 16 MINUTE),attempts=0 WHERE id=?")->execute([$id]);
gallery_claim_job($db);$row=$db->query("SELECT status,last_error FROM gallery_jobs WHERE id='$id'")->fetch();job_check($row['status']==='failed'&&$row['last_error']==='UPLOAD_RECEIVE_TIMEOUT','interrupted receiving state becomes a visible failure');
$db->prepare('DELETE FROM gallery_jobs WHERE id=?')->execute([$id]);
// GALLERY_UPLOAD_ENABLED=false: upload work stays queued, delete work still runs.
putenv('GALLERY_UPLOAD_ENABLED=false');$delete='9c999999-9999-4999-8999-999999999993';
$db->prepare("INSERT INTO gallery_jobs(id,wedding_id,album_id,kind,payload,status,created_by,created_at) VALUES(?,1,?,'upload','{}','queued',1,DATE_SUB(UTC_TIMESTAMP(),INTERVAL 1 MINUTE))")->execute([$id,$album]);
$db->prepare("INSERT INTO gallery_jobs(id,wedding_id,album_id,kind,payload,status,created_by) VALUES(?,1,?,'delete_photo','{}','queued',1)")->execute([$delete,$album]);
$claimed=gallery_claim_job($db);job_check($claimed['id']===$delete,'upload disabled: older upload work is skipped and delete work is claimed');
job_check(gallery_claim_job($db)===null,'upload disabled: upload work is never claimed');
$row=$db->query("SELECT status FROM gallery_jobs WHERE id='$id'")->fetch();job_check($row['status']==='queued','upload disabled: upload work stays queued for later');
$rejected=false;try{gallery_require_upload();}catch(ConfigException $e){$rejected=$e->category==='GALLERY_WRITE_DISABLED';}job_check($rejected,'upload disabled: web upload entry is rejected');
putenv('GALLERY_UPLOAD_ENABLED=true');$claimed=gallery_claim_job($db);job_check($claimed['id']===$id,'upload re-enabled: queued upload work resumes');
$db->prepare('DELETE FROM gallery_jobs WHERE id IN (?,?)')->execute([$id,$delete]);
echo "Gallery job state checks complete: $count passed\n";
