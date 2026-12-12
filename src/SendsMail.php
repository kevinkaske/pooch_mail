<?php
declare(strict_types=1);

namespace PoochMail;

/**
 * Gives a Pooch controller (or job) $this->mailer(), built from $this->db and $config the
 * first time it's used. It's protected, so Pooch never routes a URL to it.
 *
 *   class ApplicationController extends Controller{
 *       use PoochMail\SendsMail;
 *   }
 *
 *   $this->mailer()->send($user['email'], 'Welcome to Example', 'welcome', array('user' => $user));
 */
trait SendsMail
{
	private ?Mailer $poochMailMailer = null;

	protected function mailer(): Mailer
	{
		return $this->poochMailMailer ??= new Mailer($this->db, (array) $this->config);
	}
}
