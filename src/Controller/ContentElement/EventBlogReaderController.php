<?php

declare(strict_types=1);

/*
 * This file is part of SAC Event Blog Bundle.
 *
 * (c) Marko Cupic <m.cupic@gmx.ch>
 * @license GPL-3.0-or-later
 * For the full copyright and license information,
 * please view the LICENSE file that was distributed with this source code.
 * @link https://github.com/markocupic/sac-event-blog-bundle
 */

namespace Markocupic\SacEventBlogBundle\Controller\ContentElement;

use chillerlan\QRCode\QRCode;
use chillerlan\QRCode\QROptions;
use Codefog\HasteBundle\UrlParser;
use Contao\CalendarEventsModel;
use Contao\ContentModel;
use Contao\CoreBundle\Controller\ContentElement\AbstractContentElementController;
use Contao\CoreBundle\DependencyInjection\Attribute\AsContentElement;
use Contao\CoreBundle\Exception\PageNotFoundException;
use Contao\CoreBundle\Filesystem\FilesystemItem;
use Contao\CoreBundle\Filesystem\FilesystemUtil;
use Contao\CoreBundle\Filesystem\VirtualFilesystem;
use Contao\CoreBundle\Framework\ContaoFramework;
use Contao\CoreBundle\Routing\ScopeMatcher;
use Contao\CoreBundle\Twig\FragmentTemplate;
use Contao\CoreBundle\Util\SymlinkUtil;
use Contao\FilesModel;
use Contao\Folder;
use Contao\Input;
use Contao\MemberModel;
use Contao\StringUtil;
use Markocupic\SacEventBlogBundle\Config\PublishState;
use Markocupic\SacEventBlogBundle\Model\CalendarEventsBlogModel;
use Markocupic\SacEventToolBundle\Util\CalendarEventsUtil;
use Symfony\Component\Filesystem\Path;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;

#[AsContentElement(EventBlogReaderController::TYPE, category: 'sac_event_blog')]
class EventBlogReaderController extends AbstractContentElementController
{
    public const string TYPE = 'event_blog_reader';

    private CalendarEventsBlogModel|null $blog = null;

    private bool $isPreviewMode = false;

    public function __construct(
        private readonly CalendarEventsUtil $calendarEventsUtil,
        private readonly ContaoFramework $framework,
        private readonly ScopeMatcher $scopeMatcher,
        private readonly UrlParser $urlParser,
        private readonly VirtualFilesystem $filesStorage,
        private readonly string $projectDir,
        private readonly string $locale,
    ) {
    }

    public function __invoke(Request $request, ContentModel $model, string $section, array|null $classes = null): Response
    {
        // The element can not be rendered in the backend preview: show its name instead
        if ($this->scopeMatcher->isBackendRequest($request)) {
            return new Response('<p class="tl_gray">'.htmlspecialchars($GLOBALS['TL_LANG']['CTE'][self::TYPE][0] ?? self::TYPE).'</p>');
        }

        $page = $this->getPageModel();

        if ($this->scopeMatcher->isFrontendRequest($request)) {
            // Adapters
            $inputAdapter = $this->framework->getAdapter(Input::class);

            // Set the item from the auto_item parameter
            if (empty($inputAdapter->get('items'))) {
                $inputAdapter->setGet('items', $inputAdapter->get('auto_item'));
            }

            // Do not index or cache the page if no blog item has been specified
            if ($page && empty($inputAdapter->get('items'))) {
                $page->noSearch = 1;
                $page->cache = 0;

                return new Response('', Response::HTTP_NO_CONTENT);
            }

            if (!empty($inputAdapter->get('securityToken'))) {
                $columns = ['tl_calendar_events_blog.securityToken = ?', 'tl_calendar_events_blog.id = ?'];
                $values = [$inputAdapter->get('securityToken'), $inputAdapter->get('items')];
                $this->isPreviewMode = true;
            } else {
                $columns = ['tl_calendar_events_blog.publishState = ?', 'tl_calendar_events_blog.id = ?'];
                $values = [PublishState::PUBLISHED, $inputAdapter->get('items')];
            }

            $this->blog = $this->framework->getAdapter(CalendarEventsBlogModel::class)->findOneBy($columns, $values);

            if (null === $this->blog) {
                throw new PageNotFoundException('Page not found: '.$request->getUri());
            }
        }

        return parent::__invoke($request, $model, $section, $classes);
    }

    /**
     * @throws \Exception
     */
    protected function getResponse(FragmentTemplate $template, ContentModel $model, Request $request): Response
    {
        // Set data
        // Keep the element data (class, cssID, ...) and add the blog data
        $template->setData([...$template->getData(), ...$this->blog->row()]);

        // Twig callable
        $template->set('binToUuid', static fn (string $uuid): string => StringUtil::binToUuid($uuid));

        // Fallback if author is no more findable in tl_member
        $author = $this->framework->getAdapter(MemberModel::class)->findOneBySacMemberId($this->blog->sacMemberId);

        // Respect privacy and do not show the author name, if an author (frontend user) has deleted his account
        $template->set('authorName', null !== $author ? $author->firstname.' '.$author->lastname : 'Unbekannt');

        // !!! $event can be NULL, if the related event no more exists
        $event = $this->framework->getAdapter(CalendarEventsModel::class)->findById($this->blog->eventId);

        $template->set('event', null !== $event ? $event->row() : []);
        $template->set('blog', $this->blog->row());

        if (!$this->isPreviewMode) {
            if ($request->query->has('referer')) {
                $url = base64_decode($request->query->get('referer', ''), true);
                $url = $this->urlParser->addQueryString('show_event_blog='.$this->blog->id, $url);
            } else {
                $url = $this->urlParser->addQueryString('show_event_blog='.$this->blog->id);
            }

            // Remove facebook "fbclid" param
            $url = $this->urlParser->removeQueryString(['fbclid'], $url);

            if (!empty($url)) {
                if (null !== ($qrCodePath = $this->getQrCodeFromUrl($url))) {
                    $template->qrCodePath = $qrCodePath;
                    $template->directLink = $url;
                }
            }
        }

        // Add the gallery
        $filesystemItems = FilesystemUtil::listContentsFromSerialized($this->filesStorage, $this->blog->multiSRC ?? [])
            ->filter(static fn ($item) => \in_array($item->getExtension(true), ['jpg', 'JPG', 'png', 'PNG'], true))
        ;

        // We do not have to sort the gallery, because we us custom sorting.
        $imageList = [];

        /** @var FilesystemItem $filesystemItem */
        foreach (iterator_to_array($filesystemItems) as $filesystemItem) {
            $file = FilesModel::findByUuid(StringUtil::uuidToBin($filesystemItem->getUuid()));

            if ($file && is_file(Path::makeAbsolute($file->path, $this->projectDir))) {
                $imageList[] = [
                    'uuid' => $filesystemItem->getUuid(),
                    'href' => $file->path,
                    'meta' => $filesystemItem->getExtraMetadata()['metadata']->get($this->locale),
                ];
            }
        }

        $template->set('imageList', $imageList);

        // Add YouTube movie
        $template->set('youTubeId', !empty($this->blog->youTubeId) ? $this->blog->youTubeId : null);

        // tour tech. difficulty
        $template->set('tourTechDifficulty', $this->blog->tourTechDifficulty ?? '');

        if (null !== $event) {
            // tour instructors
            $instructorNames = $this->calendarEventsUtil->getInstructorNamesAsArray($event);

            if (!empty($instructorNames)) {
                $template->set('tourInstructors', implode(', ', $instructorNames));
            }

            // tour types
            $tourTypes = $this->calendarEventsUtil->getTourTypesAsArray($event, 'title');

            if (!empty($tourTypes)) {
                $template->set('tourTypes', implode(', ', $tourTypes));
            }

            // event dates
            $template->set('eventDates', $this->calendarEventsUtil->getEventPeriod($event, 'd.m.Y', false));

            if (empty($template->get('tourTechDifficulty')) && !empty($event->tourTechDifficulty)) {
                $tourTechDifficulties = $this->calendarEventsUtil->getTourTechDifficultiesAsArray($event);
                $template->set('tourTechDifficulty', !empty($tourTechDifficulties) ? implode(', ', $tourTechDifficulties) : null);
            }

            // event organizers
            $organizerNames = $this->calendarEventsUtil->getEventOrganizersAsArray($event);

            if (!empty($organizerNames)) {
                $template->set('eventOrganizers', implode(', ', $organizerNames));
            }
        } else {
            // The related event no longer exists: use the event dates stored in the blog
            $eventDates = [];

            if (!empty($this->blog->eventStartDate)) {
                $eventDates[] = date('d.m.Y', (int) $this->blog->eventStartDate);
            }

            if (!empty($this->blog->eventEndDate) && date('d.m.Y', (int) $this->blog->eventEndDate) !== ($eventDates[0] ?? null)) {
                $eventDates[] = date('d.m.Y', (int) $this->blog->eventEndDate);
            }

            $template->set('eventDates', implode(' - ', $eventDates));
        }

        if (!empty($this->blog->tourWaypoints)) {
            $template->set('tourWaypoints', nl2br((string) $this->blog->tourWaypoints));
        }

        if (!empty($this->blog->tourProfile)) {
            $template->set('tourProfile', nl2br((string) $this->blog->tourProfile));
        }

        if (!empty($this->blog->tourHighlights)) {
            $template->set('tourHighlights', nl2br((string) $this->blog->tourHighlights));
        }

        if (!empty($this->blog->tourPublicTransportInfo)) {
            $template->set('tourPublicTransportInfo', nl2br((string) $this->blog->tourPublicTransportInfo));
        }

        return $template->getResponse();
    }

    private function getQrCodeFromUrl(string $url): string|null
    {
        // Generate QR code folder
        $qrCodeFolder = new Folder('system/eventblogqrcodes');

        // Get the web directory as relative path --> public (or web)
        $webDir = Path::join($this->projectDir, 'public');

        // Symlink (path: 'system/eventblogqrcodes', link: 'public/system/eventblogqrcodes')
        SymlinkUtil::symlink($qrCodeFolder->path, $webDir.'/'.$qrCodeFolder->path, $this->projectDir);

        // Generate path
        $qrCodePath = \sprintf($qrCodeFolder->path.'/eventBlogQRcode_%s.png', md5($url));

        // Defaults
        $qrCodeSettings = [
            'version' => 8,
            'scale' => 4,
            'outputType' => QRCode::OUTPUT_IMAGE_PNG,
            'eccLevel' => QRCode::ECC_L,
            'cachefile' => $qrCodePath,
        ];

        $qrOptions = new QROptions($qrCodeSettings);

        // Generate QR code and return the image path
        if ((new QRCode($qrOptions))->render($url, $qrCodePath)) {
            return $qrCodePath;
        }

        return null;
    }
}
