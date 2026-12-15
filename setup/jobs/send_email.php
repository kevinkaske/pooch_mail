<?php
//Sends emails that couldn't be sent straight away, deletes old ones, and clears the text of
//ones given up on more than keep_failed_days ago.
//Copy to jobs/send_email.php and run it every few minutes from cron:
//  */5 * * * * cd /var/www/example && vendor/bin/pooch-job send_email
class SendEmailJob extends ApplicationController{
	use PoochMail\SendsMail;

	function index(){
		list($sent, $failed) = $this->mailer()->retry();
		$deleted = $this->mailer()->prune(30);
		echo 'Sent '.$sent.', still failing '.$failed.', deleted '.$deleted." older than 30 days.\n";
	}
}
