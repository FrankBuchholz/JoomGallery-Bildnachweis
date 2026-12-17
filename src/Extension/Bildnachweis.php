<?php
/**
 * *********************************************************************************
 *    @plugin     PLG_TASK_BILDNACHWEIS                                                 **
 *    @author     Frank Buchholz, frank.buchholz@web.de                           **
 *    @copyright  2026  Frank Buchholz                                            **
 *    @license    GNU General Public License version 3 or later                   **
 * *********************************************************************************
 */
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
	// (JoomGallery standard tasks use the prefix "joomgalleryTask." for their task names, but this plugin uses just "joomgallery." to avoid conflicts.)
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

	private const MAX_URL_SAMPLES         = 10;  // Maximum number of URL samples to log
	private const MAX_UNMATCHED_SAMPLES   = 10;  // Maximum number of unmatched samples to log
	private const MAX_LINKED_SAMPLES      = 3;  // Maximum number of linked samples to log
	private const MAX_REMOVED_DIV_SAMPLES = 100; // Maximum number of article samples which got div removed to log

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
		$backlinks    = (int) ($params->update_descriptions ?? 1) === 1; // Parameter: update the "Used in" backlinks in image descriptions yes/no
		$action       = (string) ($params->unused_action ?? 'list');     // Parameter: what to do with unused images: list or unpublish

		// Tasks created before this parameter existed behave like 'list'
		if (!\in_array($action, ['list', 'unpublish'], true)) {
			$action = 'list';
		}

		$unpublish = $action === 'unpublish';                                       // Unpublish unused images
		$listArt   = $action === 'list' ? (int) ($params->article_id ?? null) : 0; // Article id of the article containing the list of unused images (only for 'list')
		$db        = $this->getDatabase();                                          // Database connection
		$ok        = false;                                                         // Flag indicating whether the task completed successfully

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
			$viaUrl           = 0;  // Count of image references found via HTML attributes (src/href) in article text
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

				// Get the article id
				$articleId = (int) $a->id;

				// Joom-tags: Precheck and possessive quantifier for tags
				if (str_contains($text, 'joom')) {
					// Search image tags: {joomplu:12} or {joomgallery:12 ...}
					//if (preg_match_all('~\{joom(?:plu|gallery):(\d++)(?=[\s|}])~', $text, $m)) {
					// Accept tags without space after the id by requesting the opening brace only
					if (preg_match_all('~\{joom(?:plu|gallery):(\d++)~', $text, $m)) {
					// (Alternate option: relaxed without braces to catch html code as well)
					//if (preg_match_all('~joom(?:plu|gallery):(\d++)~', $text, $m)) {
						// For each found image ID, mark it as used in this article
						foreach ($m[1] as $id) {
								$imgArt[(int) $id][$articleId] = true;
						}
					}

					// Search category tags: {joomplucat:3} or {joomgallerycat:3 ...}
					//if (preg_match_all('~\{joom(?:plu|gallery)cat:(\d++)(?=[\s|}])~', $text, $m)) {
					// Accept tags without space after the id by requesting the opening brace only
					if (preg_match_all('~\{joom(?:plu|gallery)cat:(\d++)~', $text, $m)) {
					// (Alternate option: relaxed without braces to catch html code as well)
					//if (preg_match_all('~joom(?:plu|gallery)cat:(\d++)~', $text, $m)) {
						// For each found categogy ID, mark it as used in this article
						foreach ($m[1] as $id) {
								$catArt[(int) $id][$articleId] = true;
						}
					}

					// Find tags without space after the id
					//if (preg_match_all('~\{joom(?:plu|gallery)(?:cat)?:\d++(?![\s|}\d])~', $text, $bad)) {
							// Collect some samples showing (image ID (article ID))
							//...
					//}
				}

				// Html-tags: Precheck and optimized Regex for URLs in other src/href
				// All references are checked, not only references for images
				// Upper/lower case is ignored for regex (but not for precheck)
				// Limitation: links with apostroph are not counted (Regex [^"\']++ does not catch href="/x's")
				if ((str_contains($text, 'src') || str_contains($text, 'href'))
						&& preg_match_all('~\b(?:src|href)\s*=\s*(["\'])([^"\']++)\1~i', $text, $m)
				) {
					foreach ($m[2] as $url) {
						$iid = $this->imageIdFromUrl($url);

						// Do we know this image already?
						if ($iid > 0 && isset($images[$iid]) && !isset($imgArt[$iid][$articleId])) {
							// For each new found image ID, mark it as used in this article
							$imgArt[$iid][$articleId] = true;
							$viaUrl++;

							// Store some samples
							if (\count($urlSamples) < self::MAX_URL_SAMPLES) {
								$urlSamples[] = $iid . ' (' . $articleId . ')';
							}
						}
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

					// Do we know this image already?
					if ($iid > 0 && isset($images[$iid])) {
						// Count only associations that were not already found via tags or HTML references
						if (!isset($imgArt[$iid][$articleId])) {
							// For each new found image ID, mark it as used in this article
							$imgArt[$iid][$articleId] = true;
							$viaField++;
						}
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

			$changeKinds = ['added' => 0, 'updated' => 0, 'removed' => 0]; // Kinds of description changes for logging
			$removedIds  = []; // Image descriptions which get the div crossref removed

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
				$old = (string) $img->description;

				// Remove any existing cross-reference div including surrounding white space from the description
				$clean = trim(preg_replace(self::DIV_SPACE_RE, '', $old));

				// Build the new description by appending the cross-reference div if there are links
				$div = '';

				if ($links) {
					// Configured text in front of the links or the default text of the site language
					$usedInHtml = $usedIn !== ''
						? $this->usedInText($usedIn, implode(', ', $links))
						: Text::sprintf('PLG_TASK_BILDNACHWEIS_USED_IN', implode(', ', $links));

					$div = '<div id="crossref"><p class="crossref">' . $usedInHtml . '</p></div>';
				}

				// Combine the cleaned description and the new div, ensuring proper formatting
				$new = $clean === '' ? $div : ($div === '' ? $clean : $clean . "\n" . $div);

				// If there are links, increment the linked count and store a sample for logging
				if ($links) {
					$linked++;

					if (\count($sample) < self::MAX_LINKED_SAMPLES) {
						$sample[] = $img->id . ': ' . $div;
					}
				}

				// If the new description differs from the old one, record the change (only if the backlinks are maintained)
				if ($backlinks && $new !== $old) {
					// Nothing to add and nothing to remove: leave the description untouched (no whitespace-only changes)
					$hadDiv = (bool) preg_match(self::DIV_RE, $old);
					if ($div === '' && !$hadDiv) {
						$new = $old;
					} else {
						$changes[$img->id] = [$old, $new];

						// Classify the change: new cross reference, updated cross reference or removed cross reference
						$kind = $div === '' ? 'removed' : ($hadDiv ? 'updated' : 'added');
						$changeKinds[$kind]++;
						
						// Collect samples for images which get their div crossref removed
						if ($kind === 'removed' && \count($removedIds) < self::MAX_REMOVED_DIV_SAMPLES) {
							$removedIds[] = $img->id;
						}
					}
				}
			}

			// 4. Store list of unused images

			// Sort unused images by category ID and then by image ID for consistent ordering
			usort($unused, static function ($x, $y) {
				return [$x->catid, $x->id] <=> [$y->catid, $y->id];
			});

			// Unused images which are currently published and should be unpublished (optional)
			// Safety net: if not a single usage was found at all, the detection is suspect, so nothing is unpublished
			$toUnpublish = [];
			$noUsage     = !$imgArt && !$catArt;

			if ($unpublish && !$noUsage) {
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
						->select($db->quoteName(['id', 'title', 'introtext', 'fulltext']))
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

			// Determine if the task can proceed: without a list article ID the list is simply skipped (not an error),
			// otherwise the list article has to exist
			$ok = !$listArt || ($listArticle && $divFound);

			// 5. Log the results of the task execution

			// Articles: %1$d, Images: %2$d, Referenced: %3$d, Unused: %4$d, Descriptions to update: %5$d
			$summary = Text::sprintf(
				'PLG_TASK_BILDNACHWEIS_LOG_SUMMARY',
				\count($articles),
				\count($images),
				$linked,
				\count($unused),
				\count($changes)
			);

			if ($dryRun) {
				// (DRY RUN)
				$summary .= ' ' . Text::_('PLG_TASK_BILDNACHWEIS_LOG_DRYRUN_SUFFIX');
			}

			$this->logTask($summary);

			if (!$backlinks) {
				// Image descriptions not updated (disabled).
				$this->logTask(Text::_('PLG_TASK_BILDNACHWEIS_LOG_DESCRIPTIONS_DISABLED'));
			}

			if ($action === 'list' && !$listArt) {
				// No article selected, list of unused images skipped.
				$this->logTask(Text::_('PLG_TASK_BILDNACHWEIS_LOG_NO_ARTICLE'));
			}

			if ($unpublish && $noUsage) {
				// Not a single image usage was found. As a precaution, unused images are not unpublished.
				$this->logTask(Text::_('PLG_TASK_BILDNACHWEIS_LOG_UNPUBLISH_SKIPPED'), 'warning');
			} elseif ($unpublish && $dryRun) {
				// Unused images that would be unpublished: %d
				$this->logTask(Text::sprintf('PLG_TASK_BILDNACHWEIS_LOG_UNPUBLISH_DRYRUN', \count($toUnpublish)));
			}

			if ($divAdded) {
				$this->logTask(Text::sprintf(
					$dryRun 
						// Article %d contains no div id=\"crossref\". It would be added at the end of the introtext (dry run).
						? 'PLG_TASK_BILDNACHWEIS_LOG_DIV_WOULD_BE_ADDED' 
						//Article %d contained no div id=\"crossref\". It was added at the end of the introtext.
						: 'PLG_TASK_BILDNACHWEIS_LOG_DIV_ADDED', 
					$listArt
				));
			}

			// Intro/Fulltext images: %1$d new assignments via field, %2$d new assignments via HTML references, %3$d not assigned
			$this->logTask(Text::sprintf('PLG_TASK_BILDNACHWEIS_LOG_STATS', $viaField, $viaUrl, $unmatched));

			// Descriptions: %1$d added, %2$d updated, %3$d without reference (div removed)
			$this->logTask(Text::sprintf('PLG_TASK_BILDNACHWEIS_LOG_CHANGES', $changeKinds['added'], $changeKinds['updated'], $changeKinds['removed']));

			if ($removedIds) {
				// Reference removed for image ID: %s 
				$this->logTask(Text::sprintf('PLG_TASK_BILDNACHWEIS_LOG_REMOVED_IDS', implode(', ', $removedIds)));
			}

			// Image URLs in article texts: %1$d references (image ID (article ID)): %2$s
			$this->logTask(Text::sprintf('PLG_TASK_BILDNACHWEIS_LOG_URL_STATS', $viaUrl, implode(', ', $urlSamples)));

			if ($listArticle) {
				// List of unused images: article %1$d \"%2$s\" (%3$d images)
				$this->logTask(Text::sprintf('PLG_TASK_BILDNACHWEIS_LOG_LIST_ARTICLE', $listArt, (string) $listArticle->title, \count($unused)));
			}

			// Log samples of unmatched references for debugging purposes
			foreach ($unmatchedSamples as $u) {
				// Unmatched %s
				$this->logTask(Text::sprintf('PLG_TASK_BILDNACHWEIS_LOG_UNMATCHED', $u));
			}

			// Log samples of linked images for debugging purposes
			foreach ($sample as $s) {
				// Sample %s
				$this->logTask(Text::sprintf('PLG_TASK_BILDNACHWEIS_LOG_SAMPLE', $s));
			}

			// If the task cannot proceed, log an error message indicating that the list article is missing or does not contain a cross-reference div
			if (!$ok) {
				// Article %d was not found. List was not written.
				$this->logTask(Text::sprintf('PLG_TASK_BILDNACHWEIS_LOG_ARTICLE_MISSING', $listArt), 'error');
			}

			// If this is a dry run, return the appropriate task status without making any changes
			if ($dryRun) {
				return $ok ? TaskStatus::OK : TaskStatus::KNOCKOUT;
			}

			// 6. Update descriptions with backup

			// Get the current date and time in SQL format for backup entries
			$now = Factory::getDate()->toSql();

			// If any backup is enabled, create a backup table if it does not already exist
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
				// Written: %1$d image descriptions and article %2$d
				$this->logTask(Text::sprintf('PLG_TASK_BILDNACHWEIS_LOG_WRITTEN_WITH_ARTICLE', \count($changes), $listArt));
			} else {
				// Written: %d image descriptions
				$this->logTask(Text::sprintf('PLG_TASK_BILDNACHWEIS_LOG_WRITTEN', \count($changes)));
			}

			// Log the number of images that were unpublished
			if ($unpublish && !$noUsage) {
				// Unused images unpublished: %d
				$this->logTask(Text::sprintf('PLG_TASK_BILDNACHWEIS_LOG_UNPUBLISH', \count($toUnpublish)));
			}
		} catch (\Throwable $e) {
			try {
				// Rollback the transaction in case of an error to avoid partial updates
				$db->transactionRollback();
			} catch (\Throwable $e2) {
			}

			// Log the error message for debugging purposes
			// Error: %s
			$this->logTask(Text::sprintf('PLG_TASK_BILDNACHWEIS_LOG_ERROR', $e->getMessage()), 'error');

			return TaskStatus::KNOCKOUT;
		}

		// 7. Mark JoomGallery task queue items as completed so JoomGallery's UI shows 100% progress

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
		// The language files are installed into the global language folder (see <languages> in the manifest)
		$lang->load('plg_task_bildnachweis', JPATH_ADMINISTRATOR, $defaultLang, true);
		$lang->load('plg_task_bildnachweis', JPATH_PLUGINS . '/task/bildnachweis', $defaultLang, true);
	}

	/**
	 * Extract the image ID from a reference string (URL, joomplu tag or file name).
	 *
	 * To be checkedduring testing: Are these links covered?
	 *   <img src="images/joomgallery/details/…/foo.jpg"> (Just the filename in the html text)
	 *   /bildergalerie/images/1254-... (SEF links to the image page)
	 *
	 * @param   string  $ref     The reference string.
	 * @param   array   $byFile  Mapping of lowercase filenames to image IDs (empty: no file name matching).
	 *
	 * @return  int  The extracted image ID, or 0 if not found.
	 */
	private function imageIdFromReference(string $ref, array $byFile): int
	{
		// Decode HTML entities such as &amp; in URLs taken from HTML attributes
		$ref = html_entity_decode($ref, ENT_QUOTES | ENT_HTML5);

		// Try to find an image ID in the URL or tag
		$iid = $this->imageIdFromUrl($ref);

		if ($iid > 0 || !$byFile) {
			return $iid;
		}

		// If no ID was found, try to match the filename in the reference against the known images.
		$path = preg_split('~[#?]~', $ref)[0];

		// Extract the base name of the path, decode it, and convert to lowercase for matching
		$name = strtolower(rawurldecode(basename($path)));

		// Return the corresponding image ID from the mapping, or 0 if not found
		return $byFile[$name] ?? 0;
	}

	/**
	 * Extract the image ID from a joomplu tag or a JoomGallery image URL.
	 *
	 * Supports non-SEF URLs (index.php?option=com_joomgallery&view=image&id=11, also with double-escaped
	 * ampersands like &amp;amp;) and SEF URLs (/image/11 or /image/11-title).
	 * Wrong hits are harmless: the caller only accepts IDs of existing images, and a false "used" at worst
	 * keeps an image from being listed as unused.
	 *
	 * @param   string  $url  The URL (or tag) from an href/src attribute or an article field.
	 *
	 * @return  int  The image ID, or 0 if not found.
	 */
	private function imageIdFromUrl(string $url): int
	{
		// Resolve "&amp;" and "&amp;amp;" (double escaped) to a plain "&"
		for ($i = 0; $i < 3 && strpos($url, '&amp;') !== false; $i++) {
			$url = html_entity_decode($url, ENT_QUOTES | ENT_HTML5, 'UTF-8');
		}

		// Check for joomplu tag
		if (preg_match('~joomplu:(\d+)~', $url, $m)) {
			return (int) $m[1];
		}

		// Non-SEF URL of an image view, example: index.php?option=com_joomgallery&view=image&id=42
		// (a category link such as view=category&id=5 must not count as image)
		if (stripos($url, 'joomgallery') !== false
			&& preg_match('~[?&]view=(?:image|detail)(?:&|$)~i', $url)
			&& preg_match('~[?&]id=(\d+)~', $url, $m)) {
			return (int) $m[1];
		}

		// SEF URL, example: /joomgallery/image/42 or /component/joomgallery/image/42-title?format=raw
		if (preg_match('~/image/(\d+)(?:-|[/?#.]|$)~', $url, $m)) {
			return (int) $m[1];
		}

		return 0;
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
