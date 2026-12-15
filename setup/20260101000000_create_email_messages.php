<?php
use Phinx\Migration\AbstractMigration;

/**
 * Copy into your app's migrations folder (rename the timestamp to now), then run
 * vendor/bin/phinx migrate. One row for each email. Its text is cleared once
 * it's sent, or keep_failed_days after it's given up on, unless keep_bodies is on. Times are UTC.
 */
final class CreateEmailMessages extends AbstractMigration
{
	public function change(): void
	{
		$this->table('email_messages')
			->addColumn('to_email', 'string', ['limit' => 320])
			->addColumn('subject', 'string', ['limit' => 255])
			->addColumn('body_text', 'text', ['limit' => \Phinx\Db\Adapter\MysqlAdapter::TEXT_MEDIUM])
			->addColumn('body_html', 'text', ['limit' => \Phinx\Db\Adapter\MysqlAdapter::TEXT_MEDIUM, 'null' => true])
			//pending, sending, sent or failed
			->addColumn('status', 'string', ['limit' => 10, 'default' => 'pending'])
			->addColumn('attempts', 'integer', ['default' => 0])
			->addColumn('last_error', 'text', ['null' => true])
			->addColumn('created_at', 'datetime')
			->addColumn('locked_at', 'datetime', ['null' => true])
			->addColumn('sent_at', 'datetime', ['null' => true])
			->addIndex(['status', 'attempts'])
			->create();
	}
}
