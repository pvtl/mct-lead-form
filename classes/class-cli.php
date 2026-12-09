<?php

/**
 * WP-CLI commands for the leads held while HQ was unavailable.
 *
 * @package MCT_Lead_Form
 */

namespace MCT_Lead_Form\Classes;

use WP_CLI;

/**
 * Manage the leads held while HQ was unavailable.
 *
 * @package MCT_Lead_Form\Classes
 */
class Cli
{
	/**
	 * The lead form.
	 *
	 * @var Form
	 */
	protected $form;

	/**
	 * Constructor.
	 *
	 * @param Form $form The lead form.
	 */
	public function __construct(Form $form)
	{
		$this->form = $form;
	}

	/**
	 * Re-send the held leads to HQ now, oldest first.
	 *
	 * Does the same as the WP-Cron event that runs every 5 minutes. Stops at
	 * the first lead HQ is still unavailable for.
	 *
	 * ## OPTIONS
	 *
	 * [--retry-failed]
	 * : Also retry the records marked as failed.
	 *
	 * ## EXAMPLES
	 *
	 *     wp mct-lead-form resend-held
	 *
	 * @subcommand resend-held
	 *
	 * @param array $args       The positional arguments.
	 * @param array $assoc_args The named arguments.
	 */
	public function resend_held($args, $assoc_args)
	{
		$retry_failed = (bool) \WP_CLI\Utils\get_flag_value($assoc_args, 'retry-failed', false);

		$summary = $this->form->resend_held_leads(0, $retry_failed);

		WP_CLI::line(sprintf('Step 1 sent to HQ: %d', $summary['step1_sent']));
		WP_CLI::line(sprintf('Step 2 sent to HQ: %d', $summary['step2_sent']));
		WP_CLI::line(sprintf('Marked as failed: %d', $summary['failed']));
		WP_CLI::line(sprintf('Removed, no step 2 within 24 hours: %d', $summary['removed']));

		if ('' !== $summary['stopped']) {
			WP_CLI::warning('The run stopped early: ' . $summary['stopped'] . '.');
		}

		$this->held(array(), array());
	}

	/**
	 * Show how many leads are held. Counts only, no lead data.
	 *
	 * ## OPTIONS
	 *
	 * [--details]
	 * : List each record (hold id, time held, HQ lead id, state, attempts, last error). No names, emails, phone numbers or vehicle data.
	 *
	 * ## EXAMPLES
	 *
	 *     wp mct-lead-form held
	 *
	 * @subcommand held
	 *
	 * @param array $args       The positional arguments.
	 * @param array $assoc_args The named arguments.
	 */
	public function held($args, $assoc_args)
	{
		$counts = array(
			'step1_waiting'      => 0,
			'step2_waiting'      => 0,
			'step2_not_received' => 0,
			'failed'             => 0,
		);
		$rows   = array();
		$oldest = null;

		foreach ($this->form->get_held_leads() as $record) {
			$state = $this->form->held_lead_state($record);

			$counts[$state]++;

			if (null === $oldest) {
				$oldest = $record['created'];
			}

			$rows[] = array(
				'hold_id'    => $record['hold_id'],
				'held_at'    => gmdate('Y-m-d H:i:s', $record['created']) . ' UTC',
				'hq_lead_id' => $record['lead_id'] ? $record['lead_id'] : '',
				'state'      => $state,
				'attempts'   => $record['attempts'],
				'last_error' => $record['last_error'],
			);
		}

		WP_CLI::line(sprintf('Held records: %d', count($rows)));
		WP_CLI::line(sprintf('Step 1 waiting for HQ: %d', $counts['step1_waiting']));
		WP_CLI::line(sprintf('Step 2 waiting for HQ: %d', $counts['step2_waiting']));
		WP_CLI::line(sprintf('Step 1 sent, step 2 not received from the visitor: %d', $counts['step2_not_received']));
		WP_CLI::line(sprintf('Failed, kept for a manual check: %d', $counts['failed']));

		if (null !== $oldest) {
			WP_CLI::line(sprintf('Oldest held at: %s UTC', gmdate('Y-m-d H:i:s', $oldest)));
		}

		if ($rows && \WP_CLI\Utils\get_flag_value($assoc_args, 'details', false)) {
			\WP_CLI\Utils\format_items('table', $rows, array_keys($rows[0]));
		}
	}
}
