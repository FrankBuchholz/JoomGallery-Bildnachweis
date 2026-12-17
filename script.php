<?php
/**
 * @plugin     PLG_TASK_BILDNACHWEIS
 * @author     Frank Buchholz, frank.buchholz@web.de
 * @copyright  2026 Frank Buchholz
 * @license    GNU General Public License version 3 or later
 */

\defined('_JEXEC') or die;

use Joomla\CMS\Factory;
use Joomla\CMS\Installer\InstallerAdapter;
use Joomla\CMS\Installer\InstallerScriptInterface;
use Joomla\CMS\Version;
use Joomla\Database\DatabaseInterface;

return new class () implements InstallerScriptInterface
{
	private const TASK_TYPE  = 'joomgallery.bildnachweis';
	private const MIN_PHP    = '8.1.0';
	private const MIN_JOOMLA = '5.0.0';

	public function install(InstallerAdapter $adapter): bool
	{
		return true;
	}

	public function update(InstallerAdapter $adapter): bool
	{
		return true;
	}

	public function uninstall(InstallerAdapter $adapter): bool
	{
		try {
			$db = Factory::getContainer()->get(DatabaseInterface::class);

			// Alle automatisch oder manuell angelegten Tasks dieses Typs entfernen
			// (die Sicherungstabelle #__bildnachweis_bak bleibt bewusst erhalten)
			$query = $db->getQuery(true)
				->delete($db->quoteName('#__scheduler_tasks'))
				->where($db->quoteName('type') . ' = ' . $db->quote(self::TASK_TYPE));
			$db->setQuery($query)->execute();
		} catch (\Throwable $e) {
			// Ein Fehler hier darf die Deinstallation nicht abbrechen
			Factory::getApplication()->enqueueMessage($e->getMessage(), 'warning');
		}

		return true;
	}

	public function preflight(string $type, InstallerAdapter $adapter): bool
	{
		$app = Factory::getApplication();

		if (\version_compare(PHP_VERSION, self::MIN_PHP, '<')) {
			$app->enqueueMessage(
				$this->text(
					'Das Plugin benötigt PHP ' . self::MIN_PHP . ' oder höher.',
					'This plugin requires PHP ' . self::MIN_PHP . ' or higher.'
				),
				'error'
			);

			return false;
		}

		if (\version_compare((new Version())->getShortVersion(), self::MIN_JOOMLA, '<')) {
			$app->enqueueMessage(
				$this->text(
					'Das Plugin benötigt Joomla ' . self::MIN_JOOMLA . ' oder höher.',
					'This plugin requires Joomla ' . self::MIN_JOOMLA . ' or higher.'
				),
				'error'
			);

			return false;
		}

		// Nur ein Hinweis: JoomGallery kann auch später installiert werden
		if (!\is_dir(JPATH_ADMINISTRATOR . '/components/com_joomgallery')) {
			$app->enqueueMessage(
				$this->text(
					'JoomGallery (com_joomgallery) wurde nicht gefunden. Das Plugin benötigt JoomGallery 4.4 oder höher.',
					'JoomGallery (com_joomgallery) was not found. This plugin requires JoomGallery 4.4 or higher.'
				),
				'warning'
			);
		}

		return true;
	}

	public function postflight(string $type, InstallerAdapter $adapter): bool
	{
		if (!\in_array($type, ['install', 'discover_install'], true)) {
			return true;
		}

		$app = Factory::getApplication();

		try {
			$db = Factory::getContainer()->get(DatabaseInterface::class);

			// 1. Plugin automatisch aktivieren
			$query = $db->getQuery(true)
				->update($db->quoteName('#__extensions'))
				->set($db->quoteName('enabled') . ' = 1')
				->where($db->quoteName('type') . ' = ' . $db->quote('plugin'))
				->where($db->quoteName('folder') . ' = ' . $db->quote('task'))
				->where($db->quoteName('element') . ' = ' . $db->quote('bildnachweis'));
			$db->setQuery($query)->execute();

			// 2. Prüfen, ob bereits ein Task dieses Typs existiert
			$exists = (int) $db->setQuery(
				$db->getQuery(true)
					->select('COUNT(*)')
					->from($db->quoteName('#__scheduler_tasks'))
					->where($db->quoteName('type') . ' = ' . $db->quote(self::TASK_TYPE))
			)->loadResult();

			if ($exists > 0) {
				return true;
			}

			// 3. System-Aufgabe im Scheduler anlegen
			$now  = Factory::getDate()->toSql();
			$user = $app->getIdentity();
			$uid  = $user ? (int) $user->id : 0;

			$task = (object) [
				'asset_id'        => 0,
				'title'           => 'JoomGallery Bildnachweis',
				'type'            => self::TASK_TYPE,
				'execution_rules' => \json_encode([
					'rule-type'     => 'interval-days',
					'interval-days' => '1',
					'exec-day'      => '01',
					'exec-time'     => '03:00',
				]),
				'cron_rules'      => \json_encode([
					'type' => 'interval',
					'exp'  => 'P1D',
				]),
				'state'           => 1, // 1 = Aktiviert, 0 = Deaktiviert
				'last_exit_code'  => 0,
				'last_execution'  => null,
				'next_execution'  => $now,
				'times_executed'  => 0,
				'times_failed'    => 0,
				'locked'          => null,
				'priority'        => 0,
				'ordering'        => 0,
				'cli_exclusive'   => 0,
				'params'          => \json_encode([
					'dry_run'             => 1, // Sicherheitshalber zunächst im Testmodus (Dry-Run)
					'update_descriptions' => 1,
					'used_in_text'        => '',
					'backup'              => 1,
					'unused_action'       => 'list',
					'backup_unused'       => 1,
					'article_id'          => 0,
				]),
				'created'         => $now,
				'created_by'      => $uid,
				'note'            => 'Automatisch bei Plugin-Installation erstellt.',
			];

			$db->insertObject('#__scheduler_tasks', $task);

			$app->enqueueMessage(
				$this->text(
					'Die Aufgabe „JoomGallery Bildnachweis“ wurde im Probelauf-Modus angelegt (System → Geplante Aufgaben). Bitte dort einen Beitrag für die Liste der nicht verwendeten Bilder auswählen.',
					'The task "JoomGallery Bildnachweis" was created in dry-run mode (System → Scheduled Tasks). Please select an article for the list of unused images there.'
				),
				'message'
			);
		} catch (\Throwable $e) {
			// Die Erweiterung ist installiert, nur die Voreinstellung ist fehlgeschlagen
			$app->enqueueMessage($e->getMessage(), 'warning');
		}

		return true;
	}

	/**
	 * Meldungstext in der Backend-Sprache (Deutsch oder Englisch).
	 * Die Sprachdateien des Plugins sind während der Installation nicht zuverlässig geladen.
	 */
	private function text(string $de, string $en): string
	{
		return \strpos(Factory::getApplication()->getLanguage()->getTag(), 'de') === 0 ? $de : $en;
	}
};
