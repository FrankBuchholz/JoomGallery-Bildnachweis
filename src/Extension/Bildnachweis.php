<?php

namespace Landfrauen\Plugin\Task\Bildnachweis\Extension;

\defined('_JEXEC') or die;

use Joomla\CMS\Component\ComponentHelper;
use Joomla\CMS\Factory;
use Joomla\CMS\HTML\HTMLHelper;
use Joomla\CMS\Language\Text;
use Joomla\CMS\Plugin\CMSPlugin;
use Joomla\CMS\Router\Route;
use Joomla\Component\Scheduler\Administrator\Event\ExecuteTaskEvent;
use Joomla\Component\Scheduler\Administrator\Task\Status as TaskStatus;
use Joomla\Component\Scheduler\Administrator\Traits\TaskPluginTrait;
use Joomla\Database\DatabaseAwareTrait;
use Joomla\Event\SubscriberInterface;

/**
 * Bildnachweis plugin for Joomla.
 *
 * This plugin updates the descriptions of images in JoomGallery based on their usage in articles.
 */
final class Bildnachweis extends CMSPlugin implements SubscriberInterface
{
	use TaskPluginTrait;
	use DatabaseAwareTrait;

	// Task entry names containing "joomgallery" show up in the JoomGallery task list, too.
	protected const TASKS_MAP = [
		'joomgallery.bildnachweis' => [
			'langConstPrefix' => 'PLG_TASK_BILDNACHWEIS_TASK_RUN', // Language constant prefix for task name and description
			'method'          => 'run',                            // Method to execute when the task is run
			'form'            => 'run',                            // Form name for task options
		],
	];

	protected $autoloadLanguage = true;

	// Search pattern to identify the cross reference tag
	private const DIV_SPACE_RE = '~\s*<div\s+id=(["\'])crossref\1\s*>.*?</div>\s*~is';  // Including whitespace before and after <div>..</div>
	private const DIV_RE       =    '~<div\s+id=(["\'])crossref\1\s*>.*?</div>~is';     // Just <div>..</div>

	private const MAX_UNMATCHED_SAMPLES = 5; // Maximum number of unmatched samples to log
	private const MAX_LINKED_SAMPLES    = 3; // Maximum number of linked samples to log

	/**
	 * Get the events to which this plugin subscribes.
	 *
	 * @return  array  The events and their corresponding handler methods.
	 */
	public static function getSubscribedEvents(): array
	{
		return [
			'onTaskOptionsList'    => 'advertiseRoutines',
			'onExecuteTask'        => 'standardRoutineHandler',
			'onContentPrepareForm' => 'enhanceTaskItemForm',
		];
	}

	/**
	 * Execute the task.
	 *
	 * @param   ExecuteTaskEvent  $event  The event object.
	 *
	 * @return  int  Task status code.
	 */
	private function run(ExecuteTaskEvent $event): int
	{
		$params  = $event->getArgument('params');        // Task parameters
		$dryRun  = (int) ($params->dry_run ?? 1) === 1;  // Parameter: dry run yes/no
		$usedIn  = trim((string) ($params->used_in_text ?? '')); // Parameter: text in front of the article links, empty = language default
		// Parameters: create backup of the image descriptions / of the unused images action (article list, publish state) yes/no
		// The old single parameter 'backup' is used as fallback for tasks created before
		$backupDesc   = (int) ($params->backup ?? 1) === 1;
		$backupUnused = (int) ($params->backup_unused ?? $params->backup ?? 1) === 1;
		$backlinks = (int) ($params->update_descriptions ?? 1) === 1; // Parameter: update the "Used in" backlinks in image descriptions yes/no
		$action  = (string) ($params->unused_action ?? 'list'); // Parameter: what to do with unused images: list or unpublish

		// Tasks created before this parameter existed behave like 'list'
		if (!\in_array($action, ['list', 'unpublish'], true)) {
			$action = 'list';
		}

		$unpublish = $action === 'unpublish';                       // Unpublish unused images
		$listArt   = $action === 'list' ? (int) ($params->article_id ?? null) : 0; // Article id of the article containing the list of unused images (only for 'list')
		$db      = $this->getDatabase();                 // Database connection
		$ok      = false;                                // Flag indicating whether the task completed successfully

		// For updating the texts, use the site's default frontend language regardless of which admin or cron job triggers it
		$this->loadSiteDefaultLanguage();

		try {
			// 1. Get and process articles and images

			// Read all articles (everything except the trash can counts as "used")
			$q = $db->getQuery(true)
				->select($db->quoteName(['id', 'title', 'alias', 'catid', 'language', 'state', 'introtext', 'fulltext', 'images']))
				->from($db->quoteName('#__content'))
				->where($db->quoteName('state') . ' <> -2'); // not in trash can
			$articles = $db->setQuery($q)->loadObjectList('id');

			// Read all images
			$images = $db->setQuery(
				$db->getQuery(true)
					->select($db->quoteName(['id', 'title', 'catid', 'filename', 'description', 'published']))
					->from($db->quoteName('#__joomgallery'))
					->order($db->quoteName('id'))
			)->loadObjectList('id');

			// Build a mapping of lowercase filenames to image IDs for quick lookup
			$byFile = [];

			foreach ($images as $i) {
				$byFile[strtolower((string) $i->filename)] = (int) $i->id;
			}

			$viaField         = 0;  // Count of images referenced via intro/fulltext fields
			$viaUrl           = 0;  // Count of image references found via JoomGallery URLs in article text
			$urlSamples       = []; // Sample "imageId (articleId)" pairs for logging
			$unmatched        = 0;	// Count of images referenced but not matched to any image ID
			$unmatchedSamples = []; // Sample of unmatched references for logging
			$imgArt           = []; // Mapping of image IDs to article IDs where they are used
			$catArt           = []; // Mapping of category IDs to article IDs where they are used

			foreach ($articles as $a) {
				// The article containing the list of unused images does not count as usage.
				if ((int) $a->id === $listArt) {
					continue;
				}

				// Combine introtext and fulltext for searching
				$text = $a->introtext . "\n" . $a->fulltext;

				// Search joomplu / joomgallery tag, e.g. {joomplu:12} or {joomgallery:12 type=image|width=200}
				if (preg_match_all('~\{(?:joomplu|joomgallery):(\d+)[\s|}]~', $text, $m)) {
					// For each found image ID, mark it as used in this article
					foreach ($m[1] as $id) {
						$imgArt[(int) $id][(int) $a->id] = true;
					}
				}

				// Search JoomGallery image URLs in href/src attributes (raw or SEF URLs)
				foreach ($this->imageIdsFromHtml($text, $images) as $id) {
					$imgArt[$id][(int) $a->id] = true;
					$viaUrl++;

					if (\count($urlSamples) < 10) {
						$urlSamples[] = $id . " (" . (int) $a->id . ")";
					}
				}

				// Search joomplucat / joomgallerycat tag, e.g. {joomplucat:3} or {joomgallerycat:3 ...}
				if (preg_match_all('~\{(?:joomplucat|joomgallerycat):(\d+)[\s|}]~', $text, $m)) {
					// For each found category ID, mark it as used in this article
					foreach ($m[1] as $id) {
						$catArt[(int) $id][(int) $a->id] = true;
					}
				}

				// Consider introductory image and featured image
				$imgJson = json_decode((string) $a->images, true);

				// Check both 'image_intro' and 'image_fulltext' fields for references
				foreach (['image_intro', 'image_fulltext'] as $field) {
					$ref = trim((string) ($imgJson[$field] ?? ''));

					if ($ref === '') {
						continue;
					}

					// Determine the image ID from the reference string
					$iid = $this->imageIdFromReference($ref, $byFile);

					// If a valid image ID is found, mark it as used in this article
					if ($iid > 0 && isset($images[$iid])) {
						$imgArt[$iid][(int) $a->id] = true;
						$viaField++;
					} else {
						// If no valid image ID is found, increment the unmatched count and store a sample for logging
						$unmatched++;

						if (\count($unmatchedSamples) < self::MAX_UNMATCHED_SAMPLES) {
							$unmatchedSamples[] = $a->id . ': ' . $ref;
						}
					}
				}
			}

			// 2. Get all categories

			// Read all categories to get their titles for logging purposes
			$cats = $db->setQuery(
				$db->getQuery(true)
					->select($db->quoteName(['id', 'title']))
					->from($db->quoteName('#__joomgallery_categories'))
			)->loadObjectList('id');

			// 3. Calculate new descriptions

			$changes = []; // Array to hold changes to image descriptions
			$unused  = []; // Array to hold unused images
			$linked  = 0;  // Count of images that are linked in articles
			$sample  = []; // Sample of linked images for logging

			// Process all images
			foreach ($images as $img) {
				// Determine the articles that reference this image either directly or via its category
				$ids = ($imgArt[$img->id] ?? []) + ($catArt[$img->catid] ?? []);
				// Sort the article IDs for consistent ordering
				ksort($ids);

				// If no articles reference this image, add it to the list of unused images
				if (!$ids) {
					$unused[] = $img;
				}

				// Build a list of links to the articles that reference this image
				$links = [];

				foreach (array_keys($ids) as $aid) {
					$a = $articles[$aid];

					// Skip if the article ID is not found in the articles array (should not happen)
					if (!isset($a)) {
						continue;
					}

					// Only include articles that are published (state = 1)
					if ((int) $a->state !== 1) {
						continue;
					}

					// Create a link to the article using its URL and title
					$links[] = '<a href="' . htmlspecialchars($this->articleUrl($a), ENT_QUOTES) . '">'
						. htmlspecialchars($a->title, ENT_QUOTES) . '</a>';
				}

				// Current description of the image
				$old   = (string) $img->description; 

				// Remove any existing cross-reference div including suurounding white space from the description
				$clean = trim(preg_replace(self::DIV_SPACE_RE, '', $old)); 

				// Build the new description by appending the cross-reference div if there are links
				$div   = $links ? '<div id="crossref"><p class="crossref">' 
	                              . ($usedIn !== ''
								? $this->usedInText($usedIn, implode(', ', $links))
								: Text::sprintf('PLG_TASK_BILDNACHWEIS_USED_IN', implode(', ', $links))) 
	                              . '</p></div>'
	                            : '';

				// Combine the cleaned description and the new div, ensuring proper formatting
				$new   = $clean === '' ? $div : ($div === '' ? $clean : $clean . "\n" . $div);

				// If there are links, increment the linked count and store a sample for logging
				if ($links) {
					$linked++;

					if (\count($sample) < self::MAX_LINKED_SAMPLES) {
						$sample[] = $img->id . ': ' . $div;
					}
				}

				// If the new description differs from the old one, record the change
				if ($backlinks && $new !== $old) {
					$changes[$img->id] = [$old, $new];
				}
			}

			// 4. Store list of unused images

			// Sort unused images by category ID and then by image ID for consistent ordering
			usort($unused, static function ($x, $y) {
				return [$x->catid, $x->id] <=> [$y->catid, $y->id];
			});

			// Unused images which are currently published and should be unpublished (optional)
			$toUnpublish = [];

			if ($unpublish) {
				foreach ($unused as $u) {
					if ((int) $u->published === 1) {
						$toUnpublish[(int) $u->id] = (int) $u->published;
					}
				}
			}

			// Build an HTML list of unused images with links to their JoomGallery view pages
			$items = '';

			foreach ($unused as $u) {
				// Create a list item with a link to the image in JoomGallery, including its ID, title, and category
				$catTitle = $cats[$u->catid]->title ?? Text::sprintf('PLG_TASK_BILDNACHWEIS_CATEGORY_FALLBACK', (int) $u->catid);
				$items   .= '<li><a href="joomplulink:' . (int) $u->id . ' view=image">' 
				            . (int) $u->id 
				            . ' – ' . htmlspecialchars((string) $u->title, ENT_QUOTES)
					        . ' (' . htmlspecialchars((string) $catTitle, ENT_QUOTES) . ')' 
				            . '</a></li>';
			}

			// Get the current date and time for the list header
			$stand = HTMLHelper::_('date', 'now', Text::_('DATE_FORMAT_LC2'), true);


			// Wrap the list of unused images in a div with an ID for styling and identification
			$listeH = '<div id="crossref"><p>'
				      . Text::sprintf('PLG_TASK_BILDNACHWEIS_UNUSED_IMAGES', $stand, \count($unused))
			          . '</p><ul>'
				      . $items 
				      . '</ul></div>';

			// If a list article ID is provided, fetch the article to update its content with the list of unused images
			$listArticle = null;
			if ($listArt) {
				$listArticle = $db->setQuery(
					$db->getQuery(true)
						->select($db->quoteName(['id', 'introtext', 'fulltext']))
						->from($db->quoteName('#__content'))
						->where($db->quoteName('id') . ' = ' . $listArt)
				)->loadObject();
			}

			$newIntro = $newFull = null; // Variables to hold the new introtext and fulltext for the list article
			$divFound = false;           // Flag to indicate whether a cross-reference div was found in the list article
			$divAdded = false;           // Flag: placeholder div was missing and is added to the list article

			if ($listArticle) {
				// Define a callback function to replace the cross-reference div with the new list of unused images
				$cb = static function () use ($listeH) {
					return $listeH;
				};

				// Search cross reference tag

				// Replace the first occurrence of the cross-reference div in introtext and fulltext with the new list
				$c1 = $c2 = 0; // Counters for the number of replacements made in introtext and fulltext
				$newIntro = preg_replace_callback(self::DIV_RE, $cb, (string) $listArticle->introtext, 1, $c1);
				$newFull  = preg_replace_callback(self::DIV_RE, $cb, (string) $listArticle->fulltext, 1, $c2);
				// Determine if any replacements were made in either introtext or fulltext
				$divFound = ($c1 + $c2) > 0;

				// No placeholder yet (e.g. a freshly created article): add the list at the end of the introtext
				if (!$divFound) {
					$newIntro = trim((string) $listArticle->introtext) === ''
						? $listeH
						: rtrim((string) $listArticle->introtext) . "\n" . $listeH;
					$newFull  = (string) $listArticle->fulltext;
					$divFound = true;
					$divAdded = true;
				}
			}

			// Determine if the task can proceed based on whether the list article exists and contains a cross-reference div
			// Without a list article ID the list is simply skipped (not an error)
			$ok = !$listArt || ($listArticle && $divFound);

			// Log the results of the task execution
			$summary = Text::sprintf(
				'PLG_TASK_BILDNACHWEIS_LOG_SUMMARY',
				\count($articles),
				\count($images),
				$linked,
				\count($unused),
				\count($changes)
			);

			if ($dryRun) {
				$summary .= ' ' . Text::_('PLG_TASK_BILDNACHWEIS_LOG_DRYRUN_SUFFIX');
			}

			$this->logTask($summary);

			if (!$backlinks) {
				$this->logTask(Text::_('PLG_TASK_BILDNACHWEIS_LOG_DESCRIPTIONS_DISABLED'));
			}

			if ($action === 'list' && !$listArt) {
				$this->logTask(Text::_('PLG_TASK_BILDNACHWEIS_LOG_NO_ARTICLE'));
			}

			if ($unpublish) {
				$this->logTask(Text::sprintf($dryRun ? 'PLG_TASK_BILDNACHWEIS_LOG_UNPUBLISH_DRYRUN' : 'PLG_TASK_BILDNACHWEIS_LOG_UNPUBLISH', \count($toUnpublish)));
			}

			if ($divAdded) {
				$this->logTask(Text::sprintf($dryRun ? "PLG_TASK_BILDNACHWEIS_LOG_DIV_WOULD_BE_ADDED" : "PLG_TASK_BILDNACHWEIS_LOG_DIV_ADDED", $listArt));
			}

			// Log the counts of images referenced via intro/fulltext fields and unmatched references
			$this->logTask(Text::sprintf('PLG_TASK_BILDNACHWEIS_LOG_FIELD_STATS', $viaField, $unmatched));

			// Log image references found via JoomGallery URLs in article texts
			$this->logTask(Text::sprintf('PLG_TASK_BILDNACHWEIS_LOG_URL_STATS', $viaUrl, implode(', ', $urlSamples)));

			// Log samples of unmatched references for debugging purposes
			foreach ($unmatchedSamples as $u) {
				$this->logTask(Text::sprintf('PLG_TASK_BILDNACHWEIS_LOG_UNMATCHED', $u));
			}

			// Log samples of linked images for debugging purposes
			foreach ($sample as $s) {
				$this->logTask(Text::sprintf('PLG_TASK_BILDNACHWEIS_LOG_SAMPLE', $s));
			}

			// If the task cannot proceed, log an error message indicating that the list article is missing or does not contain a cross-reference div
			if (!$ok) {
				$this->logTask(Text::sprintf('PLG_TASK_BILDNACHWEIS_LOG_ARTICLE_MISSING', $listArt), 'error');
			}

			// If this is a dry run, return the appropriate task status without making any changes
			if ($dryRun) {
				return $ok ? TaskStatus::OK : TaskStatus::KNOCKOUT;
			}

			// 5. Update descriptions with backup

			// Get the current date and time in SQL format for backup entries
			$now = Factory::getDate()->toSql();

			// If backup is enabled, create a backup table if it does not already exist
			if (($backupDesc && $backlinks) || $backupUnused) {
				$db->setQuery(
					'CREATE TABLE IF NOT EXISTS ' . $db->quoteName('#__bildnachweis_bak')
					. ' (id INT UNSIGNED NOT NULL AUTO_INCREMENT, lauf DATETIME NOT NULL, typ VARCHAR(12) NOT NULL,'
					. ' objekt_id INT UNSIGNED NOT NULL, text1 MEDIUMTEXT NULL, text2 MEDIUMTEXT NULL,'
					. ' PRIMARY KEY (id), KEY lauf (lauf)) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci'
				)->execute();
			}

			// Start a database transaction to ensure atomicity of the updates
			$db->transactionStart();

			// Update image descriptions in JoomGallery
			foreach ($changes as $id => [$old, $new]) {
				// If backup is enabled, insert a backup entry for the old description
				if ($backupDesc) {
					$row = (object) [
						'lauf'      => $now, 
						'typ'       => 'bild', 
						'objekt_id' => $id, 
						'text1'     => $old, 
						'text2'     => null,
					];
					$db->insertObject('#__bildnachweis_bak', $row);
				}

				// Update the description of the image in JoomGallery
				$upd = (object) ['id' => $id, 'description' => $new];

				// Update the image description in the database
				$db->updateObject('#__joomgallery', $upd, 'id');
			}

			// Unpublish unused images (optional), the previous state is backed up as type 'bild_pub'
			foreach ($toUnpublish as $id => $oldState) {
				if ($backupUnused) {
					$row = (object) [
						'lauf'      => $now,
						'typ'       => 'bild_pub',
						'objekt_id' => $id,
						'text1'     => (string) $oldState,
						'text2'     => null,
					];
					$db->insertObject('#__bildnachweis_bak', $row);
				}

				$db->setQuery(
					$db->getQuery(true)
						->update($db->quoteName('#__joomgallery'))
						->set($db->quoteName('published') . ' = 0')
						->where($db->quoteName('id') . ' = ' . (int) $id)
						->where($db->quoteName('published') . ' = 1')
				)->execute();
			}

			// Update the list article with the new introtext and fulltext if they have changed
			if ($ok && $listArticle && ($newIntro !== $listArticle->introtext || $newFull !== $listArticle->fulltext)) {
				// If backup is enabled, insert a backup entry for the old introtext and fulltext of the list article
				if ($backupUnused) {
					$row = (object) [
						'lauf'      => $now, 
						'typ'       => 'artikel', 
						'objekt_id' => $listArt,
						'text1'     => $listArticle->introtext, 
						'text2'     => $listArticle->fulltext,
					];
					$db->insertObject('#__bildnachweis_bak', $row);
				}

				// Update the introtext and fulltext of the list article in the database
				$updA = (object) [
					'id'        => $listArt, 
					'introtext' => $newIntro, 
					'fulltext'  => $newFull, 
					'modified'  => $now,
				];

				// Update the list article in the database
				$db->updateObject('#__content', $updA, 'id');
			}

			// Commit the transaction to save all changes to the database
			$db->transactionCommit();

			// Log the number of image descriptions and articles that were updated
			if ($ok && $listArticle) {
				$this->logTask(Text::sprintf('PLG_TASK_BILDNACHWEIS_LOG_WRITTEN_WITH_ARTICLE', \count($changes), $listArt));
			} else {
				$this->logTask(Text::sprintf('PLG_TASK_BILDNACHWEIS_LOG_WRITTEN', \count($changes)));
			}
		} catch (\Throwable $e) {
			try {
				// Rollback the transaction in case of an error to avoid partial updates
				$db->transactionRollback();
			} catch (\Throwable $e2) {
			}

			// Log the error message for debugging purposes
			$this->logTask(Text::sprintf('PLG_TASK_BILDNACHWEIS_LOG_ERROR', $e->getMessage()), 'error');

			return TaskStatus::KNOCKOUT;
		}

		// 6. Mark JoomGallery task queue items as completed so JoomGallery's UI shows 100% progress

		// Get the scheduler task ID from the event arguments
		$schedulerTaskId = (int) $event->getArgument('subject')->id;

		if ($schedulerTaskId > 0) {
			// Get the corresponding JoomGallery task ID from the database
			$jgTaskId = (int) $db->setQuery(
				$db->getQuery(true)
					->select($db->quoteName('id'))
					->from($db->quoteName('#__joomgallery_tasks'))
					->where($db->quoteName('taskid') . ' = ' . $schedulerTaskId)
			)->loadResult();

			if ($jgTaskId > 0) {
				// Update the status of all task items associated with the JoomGallery task to 'completed'
				$db->setQuery(
					$db->getQuery(true)
						->update($db->quoteName('#__joomgallery_task_items'))
						->set($db->quoteName('status')    . ' = ' . $db->quote('completed'))
						->where($db->quoteName('task_id') . ' = ' . $jgTaskId)
				)->execute();
			}
		}

		// Return the appropriate task status based on whether the task completed successfully
		return $ok ? TaskStatus::OK : TaskStatus::KNOCKOUT;
	}

	/**
	 * Load the site's default frontend language for translations.
	 *
	 * This ensures that the plugin uses the correct language strings regardless of the backend or cron job language settings.
	 */
	private function loadSiteDefaultLanguage(): void
	{
		$defaultLang = ComponentHelper::getParams('com_languages')->get('site', 'de-DE');
		$lang        = Factory::getApplication()->getLanguage();
		$lang->load('plg_task_bildnachweis', JPATH_PLUGINS . '/task/bildnachweis', $defaultLang, true);
	}

	/**
	 * Extract the image ID from a reference string.
	 *
	 * @param   string  $ref     The reference string.
	 * @param   array   $byFile  Mapping of lowercase filenames to image IDs.
	 *
	 * @return  int  The extracted image ID, or 0 if not found.
	 */
	private function imageIdFromReference(string $ref, array $byFile): int
	{
		// Check for joomplu tag
		if (preg_match('~joomplu:(\d+)~', $ref, $m)) {
			return (int) $m[1];
		}

		// Does the URL contain "joomgallery"? If so, try to extract the image ID from the URL parameters or path.
		if (stripos($ref, 'joomgallery') !== false) {
			// Check for id parameter in the URL, example: index.php?option=com_joomgallery&view=image&id=42
			if (preg_match('~[?&]id=(\d+)~', $ref, $m)) {
				return (int) $m[1];
			}

			// Check for /image/{id} pattern in the URL, example: /joomgallery/image/42
			if (preg_match('~/image/(\d+)(?:-|[/?#]|$)~', $ref, $m)) {
				return (int) $m[1];
			}
		}

		// If no ID was found, try to match the filename in the reference against the known images.
		$path = preg_split('~[#?]~', $ref)[0];

		// Extract the base name of the path, decode it, and convert to lowercase for matching
		$name = strtolower(rawurldecode(basename($path)));

		// Return the corresponding image ID from the mapping, or 0 if not found
		return $byFile[$name] ?? 0;
	}

	/**
	 * Build the "Used in" text from the configured text.
	 *
	 * The text is escaped, the placeholder {links} (or %s) is replaced by the already prepared links.
	 * Without a placeholder the links are appended after a space.
	 *
	 * @param   string  $text   The configured text (plain text).
	 * @param   string  $links  The links as HTML.
	 *
	 * @return  string  HTML.
	 */
	private function usedInText(string $text, string $links): string
	{
		$text = htmlspecialchars($text, ENT_QUOTES);

		if (strpos($text, '{links}') !== false || strpos($text, '%s') !== false) {
			return str_replace(['{links}', '%s'], $links, $text);
		}

		return $text . ' ' . $links;
	}

	/**
	 * Find JoomGallery image IDs in the URLs of href/src attributes of an HTML text.
	 *
	 * Supports non-SEF URLs (index.php?option=com_joomgallery&view=image&id=11, also
	 * with double-escaped ampersands like &amp;amp;) and SEF URLs (/image/11 or /image/11-title).
	 * Multiple hits of the same image are collapsed.
	 *
	 * @param   string  $text    The HTML text (introtext and fulltext).
	 * @param   array   $images  Known images, indexed by image ID.
	 *
	 * @return  int[]  Unique, existing image IDs.
	 */
	private function imageIdsFromHtml(string $text, array $images): array
	{
		$ids = [];

		if (!preg_match_all('~\b(?:href|src)\s*=\s*(["\'])(.*?)\1~is', $text, $m)) {
			return $ids;
		}

		foreach ($m[2] as $url) {
			// Resolve "&amp;" and "&amp;amp;" (double escaped) to a plain "&"
			for ($i = 0; $i < 3 && strpos($url, '&amp;') !== false; $i++) {
				$url = html_entity_decode($url, ENT_QUOTES | ENT_HTML5, 'UTF-8');
			}

			$id = 0;

			if (preg_match('~[?&]option=com_joomgallery(?:&|$)~i', $url)) {
				// Non-SEF URL: only image views count
				if (preg_match('~[?&]view=image(?:&|$)~i', $url) && preg_match('~[?&]id=(\d+)~', $url, $n)) {
					$id = (int) $n[1];
				}
			} elseif (preg_match('~/image/(\d+)(?:-|[/?#.]|$)~', $url, $n)) {
				// SEF URL, example: /joomgallery/image/11
				$id = (int) $n[1];
			}

			// Only count images which exist in the gallery
			if ($id > 0 && isset($images[$id])) {
				$ids[$id] = $id;
			}
		}

		return array_values($ids);
	}

	/**
	 * Get the URL of an article.
	 *
	 * @param   object  $a  Article object.
	 *
	 * @return  string  URL of the article.
	 */
	private function articleUrl(object $a): string
	{
		try {
			// Use Joomla's RouteHelper to generate the article route
			$route = \Joomla\Component\Content\Site\Helper\RouteHelper::getArticleRoute(
				$a->id . ':' . $a->alias, 
				(int) $a->catid, 
				(string) $a->language
			);

			// Generate the full URL for the article, ignoring TLS and not using the absolute URL
			$url = Route::link('site', $route, false, Route::TLS_IGNORE, false);

			// Remove the /administrator prefix from the URL if present, as we want a frontend URL
			$url = preg_replace('~^/administrator~', '', $url);

			return $url;
		} catch (\Throwable $e) {
			// If an error occurs while generating the route, fall back to a simple URL using the article ID
			return '/index.php?option=com_content&view=article&id=' . (int) $a->id;
		}
	}
}
