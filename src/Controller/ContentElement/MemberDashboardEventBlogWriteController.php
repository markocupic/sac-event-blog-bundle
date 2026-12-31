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

use Codefog\HasteBundle\Form\Form;
use Codefog\HasteBundle\UrlParser;
use Contao\CalendarEventsModel;
use Contao\ContentModel;
use Contao\Controller;
use Contao\CoreBundle\Controller\ContentElement\AbstractContentElementController;
use Contao\CoreBundle\Csrf\ContaoCsrfTokenManager;
use Contao\CoreBundle\DependencyInjection\Attribute\AsContentElement;
use Contao\CoreBundle\Framework\ContaoFramework;
use Contao\CoreBundle\Monolog\ContaoContext;
use Contao\CoreBundle\Routing\ScopeMatcher;
use Contao\CoreBundle\Twig\FragmentTemplate;
use Contao\Dbafs;
use Contao\File;
use Contao\FilesModel;
use Contao\FrontendUser;
use Contao\Input;
use Contao\Message;
use Contao\PageModel;
use Contao\StringUtil;
use Contao\System;
use Contao\Validator;
use Doctrine\DBAL\Connection;
use Markocupic\ContaoFilepondUploader\Widget\FilepondFrontendWidget;
use Markocupic\SacEventBlogBundle\Config\PublishState;
use Markocupic\SacEventBlogBundle\Model\CalendarEventsBlogModel;
use Markocupic\SacEventBlogBundle\Upload\Exception\ImageUploadException;
use Markocupic\SacEventBlogBundle\Upload\ImageUploadHandler;
use Markocupic\SacEventBlogBundle\Validator\ImageUploadValidator;
use Markocupic\SacEventToolBundle\Config\EventExecutionState;
use Markocupic\SacEventToolBundle\Model\CalendarEventsMemberModel;
use Markocupic\SacEventToolBundle\Util\CalendarEventsUtil;
use Psr\Log\LogLevel;
use Symfony\Bundle\SecurityBundle\Security;
use Symfony\Component\Filesystem\Filesystem;
use Symfony\Component\Filesystem\Path;
use Symfony\Component\Finder\Finder;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\RequestStack;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Exception\UnauthorizedHttpException;
use Symfony\Contracts\Translation\TranslatorInterface;

#[AsContentElement(MemberDashboardEventBlogWriteController::TYPE, category: 'sac_event_blog')]
class MemberDashboardEventBlogWriteController extends AbstractContentElementController
{
    public const string TYPE = 'member_dashboard_write_event_blog';

    private FrontendUser|null $user = null;

    private PageModel|null $page;

    public function __construct(
        private readonly CalendarEventsUtil $calendarEventsUtil,
        private readonly Connection $connection,
        private readonly ContaoCsrfTokenManager $contaoCsrfTokenManager,
        private readonly ContaoFramework $framework,
        private readonly ImageUploadHandler $imageUploadHandler,
        private readonly ImageUploadValidator $imageUploadValidator,
        private readonly RequestStack $requestStack,
        private readonly ScopeMatcher $scopeMatcher,
        private readonly Security $security,
        private readonly TranslatorInterface $translator,
        private readonly UrlParser $urlParser,
        private readonly string $eventBlogAssetDir,
        private readonly string $locale,
        private readonly string $projectDir,
        private readonly string $tmpPath,
    ) {
        // Get logged in member object
        if (($user = $this->security->getUser()) instanceof FrontendUser) {
            $this->user = $user;
        }
    }

    public function __invoke(Request $request, ContentModel $model, string $section, array|null $classes = null): Response
    {
        // The element can not be rendered in the backend preview: show its name instead
        if ($this->scopeMatcher->isBackendRequest($request)) {
            return new Response('<p class="tl_gray">'.htmlspecialchars($GLOBALS['TL_LANG']['CTE'][self::TYPE][0] ?? self::TYPE).'</p>');
        }

        $page = $this->getPageModel();

        if ($this->scopeMatcher->isFrontendRequest($request)) {
            if (null !== $page) {
                // Neither cache nor search page
                $page->noSearch = 1;
                $page->cache = 0;
                $page->clientCache = 0;

                // Set the page object
                $this->page = $page;
            }
        }

        return parent::__invoke($request, $model, $section, $classes);
    }

    public static function getFormFieldConfig(string $fieldName): array
    {
        $fieldConfigs = [
            'title' => [
                'decodeEntities' => true,
                'mandatory' => true,
                'maxlength' => 255,
            ],
            'eventSubstitutionText' => [
                'maxlength' => 128,
            ],
            'text' => [
                'decodeEntities' => true,
                'mandatory' => true,
                'maxlength' => 1700,
                'rows' => 8,
            ],
            'tourWaypoints' => [
                'decodeEntities' => true,
                'mandatory' => true,
                'maxlength' => 300,
                'placeholder' => 'z.B. Engelberg 1000 m - Herrenrüti 1083 m - Galtiberg 1800 m - Einstieg 2000 m',
                'rows' => 5,
            ],
            'tourProfile' => [
                'decodeEntities' => true,
                'mandatory' => true,
                'placeholder' => 'z.B. Aufst: 1500 Hm/8 h, Abst: 1500 Hm/3 h',
                'rows' => 5,
            ],
            'tourTechDifficulty' => [
                'decodeEntities' => true,
                'mandatory' => true,
                'rows' => 5,
            ],
            'tourHighlights' => [
                'class' => 'publish-clubmagazine-field',
                'decodeEntities' => true,
                'mandatory' => true,
                'rows' => 5,
            ],
            'tourPublicTransportInfo' => [
                'class' => 'publish-clubmagazine-field',
                'decodeEntities' => true,
                'rows' => 5,
            ],
            'youTubeId' => [
                'maxlength' => 11,
                'placeholder' => 'z.B. G02hYgT3nGw',
            ],
        ];

        return $fieldConfigs[$fieldName];
    }

    /**
     * @throws \Exception
     */
    protected function getResponse(FragmentTemplate $template, ContentModel $model, Request $request): Response
    {
        $template->set('showDashboard', true);

        // Do not allow for not authorized users
        if (null === $this->user) {
            throw new UnauthorizedHttpException('Not authorized. Please log in as frontend user.');
        }

        // Set adapters
        $messageAdapter = $this->framework->getAdapter(Message::class);
        $validatorAdapter = $this->framework->getAdapter(Validator::class);
        $calendarEventsModelAdapter = $this->framework->getAdapter(CalendarEventsModel::class);
        $calendarEventsMemberModelAdapter = $this->framework->getAdapter(CalendarEventsMemberModel::class);
        $calendarEventsBlogModelAdapter = $this->framework->getAdapter(CalendarEventsBlogModel::class);
        $controllerAdapter = $this->framework->getAdapter(Controller::class);
        $inputAdapter = $this->framework->getAdapter(Input::class);
        $stringUtilAdapter = $this->framework->getAdapter(StringUtil::class);

        // Load language file
        $controllerAdapter->loadLanguageFile('tl_calendar_events_blog');

        // Handle messages
        if (empty($this->user->email) || !$validatorAdapter->isEmail($this->user->email)) {
            $template->set('showDashboard', false);
            $messageAdapter->addInfo($this->translator->trans('ERR.md_write_event_blog_emailAddressNotFound', [], 'contao_default'));

            $this->addMessagesToTemplate($template);

            return $template->getResponse();
        }

        $event = $calendarEventsModelAdapter->findById($inputAdapter->get('eventId'));

        if (null === $event) {
            $template->set('showDashboard', false);
            $messageAdapter->addError($this->translator->trans('ERR.md_write_event_blog_eventNotFound', [$inputAdapter->get('eventId')], 'contao_default'));

            $this->addMessagesToTemplate($template);

            return $template->getResponse();
        }

        // Check if blog already exists
        $blog = CalendarEventsBlogModel::findOneBySacMemberIdAndEventId($this->user->sacMemberId, $event->id);

        if (null === $blog) {
            if ($event->endDate + $model->eventBlogTimeSpanForCreatingNew * 24 * 60 * 60 < time()) {
                // Do not allow blogging for old events
                $template->set('showDashboard', false);
                $messageAdapter->addError($this->translator->trans('ERR.md_write_event_blog_createBlogDeadlineExpired', [], 'contao_default'));

                $this->addMessagesToTemplate($template);

                return $template->getResponse();
            }

            if (!$messageAdapter->hasError()) {
                $isAllowed = false;
                $minStartDate = $model->eventBlogTimeSpanForCreatingNew > 0 ? time() - $model->eventBlogTimeSpanForCreatingNew * 24 * 3600 : time();

                $queryOptions = [
                    'startTstamp' => $minStartDate,
                    'endTstamp' => time(),
                    'blnInstructorRole' => true,
                    'blnShowEventsWithParticipationOnly' => true,
                ];

                $allowedEvents = $calendarEventsMemberModelAdapter->findEventsByMemberId($this->user->id, $queryOptions);

                foreach ($allowedEvents as $allowedEvent) {
                    if ((int) $allowedEvent['id'] === (int) $inputAdapter->get('eventId')) {
                        $isAllowed = true;
                    }
                }

                // User has not participated on the event neither as guide nor as participant and is not allowed to write a report
                if (!$isAllowed) {
                    $template->set('showDashboard', false);
                    $messageAdapter->addError($this->translator->trans('ERR.md_write_event_blog_writingPermissionDenied', [], 'contao_default'));

                    $this->addMessagesToTemplate($template);

                    return $template->getResponse();
                }
            }

            // Create new
            $eventDates = [];
            $eventDateRows = $stringUtilAdapter->deserialize($event->eventDates, true);

            foreach ($eventDateRows as $eventDateRow) {
                $eventDates[] = $eventDateRow['new_repeat'];
            }

            $values = [
                'title' => $event->title,
                'eventTitle' => $event->title,
                'eventSubstitutionText' => EventExecutionState::STATE_NOT_EXECUTED_LIKE_PREDICTED === $event->executionState && '' !== $event->eventSubstitutionText ? $stringUtilAdapter->substr($event->eventSubstitutionText, 128) : '',
                'eventStartDate' => $event->startDate,
                'eventEndDate' => $event->endDate,
                'organizers' => $event->organizers,
                'eventDates' => serialize($eventDates),
                'authorName' => $this->user->firstname.' '.$this->user->lastname,
                // tl_member.sacMemberId is NULL if the member has no SAC member id
                'sacMemberId' => (int) $this->user->sacMemberId,
                'eventId' => $inputAdapter->get('eventId'),
                'tstamp' => time(),
                'dateAdded' => time(),
            ];

            $affectedRows = $this->connection->insert('tl_calendar_events_blog', $values);

            // Set security token for the frontend preview.
            if ($affectedRows) {
                $blogId = $this->connection->lastInsertId();

                $values = [
                    'securityToken' => md5((string) random_int(100000000, 999999999)).$blogId,
                ];

                $this->connection->update('tl_calendar_events_blog', $values, ['id' => $blogId]);

                $blog = $calendarEventsBlogModelAdapter->findById($blogId);
            }
        }

        if (empty($blog)) {
            throw new \Exception('Blog model not found.');
        }

        $template->set('request_token', $this->contaoCsrfTokenManager->getDefaultTokenValue());
        $template->set('event', $event->row);
        $template->set('eventId', $event->id);
        $template->set('eventName', $event->title);
        $template->set('executionState', $event->executionState);
        $template->set('eventSubstitutionText', $event->eventSubstitutionText);
        $template->set('youTubeId', $blog->youTubeId);
        $template->set('text', $blog->text);
        $template->set('title', $blog->title);
        $template->set('publishState', (int) $blog->publishState);
        $template->set('eventPeriod', $this->calendarEventsUtil->getEventPeriod($event));

        // Get the gallery
        $template->set('images', $this->getGalleryImages($blog));

        if ('' !== $blog->tourWaypoints) {
            $template->set('tourWaypoints', nl2br((string) $blog->tourWaypoints));
        }

        if ('' !== $blog->tourProfile) {
            $template->set('tourProfile', nl2br((string) $blog->tourProfile));
        }

        if ('' !== $blog->tourTechDifficulty) {
            $template->set('tourTechDifficulty', nl2br((string) $blog->tourTechDifficulty));
        }

        if ('' !== $blog->tourHighlights) {
            $template->set('tourHighlights', nl2br((string) $blog->tourHighlights));
        }

        if ('' !== $blog->tourPublicTransportInfo) {
            $template->set('tourPublicTransportInfo', nl2br((string) $blog->tourPublicTransportInfo));
        }

        // Generate forms
        $template->set('objEventBlogTextAndYoutubeForm', $this->generateTextAndYoutubeForm($blog));
        $template->set('objEventBlogImageUploadForm', $this->generatePictureUploadForm($blog, $model));

        // Image dimension and max upload file size restrictions
        $template->set('maxImageWidth', $model->eventBlogMaxImageWidth);
        $template->set('maxImageHeight', $model->eventBlogMaxImageHeight);
        $template->set('maxImageFileSize', $model->eventBlogMaxImageFileSize);

        // Get the preview link
        $template->set('previewLink', $this->getPreviewLink($blog, $model));

        // Twig callable
        $template->set('binToUuid', static fn (string $uuid): string => StringUtil::binToUuid($uuid));

        // Check if all images are labeled with a legend and a photographer name
        if (PublishState::STILL_IN_PROGRESS === (int) $blog->publishState) {
            if (!$this->validateImageUploads($blog)) {
                $messageAdapter->addInfo($this->translator->trans('ERR.md_write_event_blog_missingImageLegend', [], 'contao_default'));
            }
        }

        // Add messages to template
        $this->addMessagesToTemplate($template);

        return $template->getResponse();
    }

    /**
     * @throws \Exception
     */
    private function getGalleryImages(CalendarEventsBlogModel $blog): array
    {
        /** @var Validator $validatorAdapter */
        $validatorAdapter = $this->framework->getAdapter(Validator::class);

        /** @var StringUtil $stringUtilAdapter */
        $stringUtilAdapter = $this->framework->getAdapter(StringUtil::class);

        /** @var FilesModel $filesModelAdapter */
        $filesModelAdapter = $this->framework->getAdapter(FilesModel::class);

        $images = [];
        $imageUuids = $stringUtilAdapter->deserialize($blog->multiSRC, true);

        foreach ($imageUuids as $uuid) {
            if ($validatorAdapter->isUuid($uuid)) {
                $fileModel = $filesModelAdapter->findByUuid($uuid);

                if (null !== $fileModel) {
                    if (is_file($this->projectDir.'/'.$fileModel->path)) {
                        $file = new File($fileModel->path);

                        if ($file->isImage) {
                            $meta = $stringUtilAdapter->deserialize($fileModel->meta, true);

                            $images[] = [
                                'id' => $fileModel->id,
                                'path' => $fileModel->path,
                                'uuid' => $fileModel->uuid,
                                'name' => $file->basename,
                                'singleSRC' => $fileModel->path,
                                'title' => $stringUtilAdapter->specialchars($file->basename),
                                'filesModel' => $fileModel->current(),
                                'caption' => $meta[$this->locale]['caption'] ?? '',
                                'photographer' => $meta[$this->locale]['photographer'] ?? '',
                                'alt' => $meta[$this->locale]['alt'] ?? '',
                            ];
                        }
                    }
                }
            }
        }

        return array_values($images);
    }

    private function generateTextAndYoutubeForm(CalendarEventsBlogModel $blog): string
    {
        /** @var Controller $controllerAdapter */
        $controllerAdapter = $this->framework->getAdapter(Controller::class);

        /** @var Input $inputAdapter */
        $inputAdapter = $this->framework->getAdapter(Input::class);

        $form = new Form(
            'form-event-blog-text-and-youTube',
            'POST',
        );

        $uri = $this->requestStack->getCurrentRequest()->getUri();
        $form->setAction($uri);

        // Title
        $form->addFormField('title', [
            'label' => $this->translator->trans('FORM.md_write_event_blog_title', [], 'contao_default'),
            'inputType' => 'text',
            'eval' => self::getFormFieldConfig('title'),
            'value' => $this->getTourTitle($blog),
        ]);

        // Text
        $form->addFormField('text', [
            'label' => $this->translator->trans('FORM.md_write_event_blog_text', [self::getFormFieldConfig('text')['maxlength']], 'contao_default'),
            'inputType' => 'textarea',
            'eval' => self::getFormFieldConfig('text'),
            'value' => (string) $blog->text,
        ]);

        $form->getWidget('text')->addAttribute('data-maxlength', self::getFormFieldConfig('text')['maxlength']);

        // Tour waypoints
        $form->addFormField('tourWaypoints', [
            'label' => $this->translator->trans('FORM.md_write_event_blog_tourWaypoints', [], 'contao_default'),
            'inputType' => 'textarea',
            'eval' => self::getFormFieldConfig('tourWaypoints'),
            'value' => $this->getTourWaypoints($blog),
        ]);

        // Tour profile
        $form->addFormField('tourProfile', [
            'label' => $this->translator->trans('FORM.md_write_event_blog_tourProfile', [], 'contao_default'),
            'inputType' => 'textarea',
            'eval' => self::getFormFieldConfig('tourProfile'),
            'value' => $this->getTourProfile($blog),
        ]);

        // Tour difficulties
        $form->addFormField('tourTechDifficulty', [
            'label' => $this->translator->trans('FORM.md_write_event_blog_tourTechDifficulty', [], 'contao_default'),
            'inputType' => 'textarea',
            'eval' => self::getFormFieldConfig('tourTechDifficulty'),
            'value' => $this->getTourTechDifficulties($blog),
        ]);

        // Tour highlights (not mandatory)
        $form->addFormField('tourHighlights', [
            'label' => $this->translator->trans('FORM.md_write_event_blog_tourHighlights', [], 'contao_default'),
            'inputType' => 'textarea',
            'eval' => self::getFormFieldConfig('tourHighlights'),
            'value' => (string) $blog->tourHighlights,
        ]);

        // Tour public transport info
        $form->addFormField('tourPublicTransportInfo', [
            'label' => $this->translator->trans('FORM.md_write_event_blog_tourPublicTransportInfo', [], 'contao_default'),
            'inputType' => 'textarea',
            'eval' => self::getFormFieldConfig('tourPublicTransportInfo'),
            'value' => (string) $blog->tourPublicTransportInfo,
        ]);

        // YouTube ID
        $form->addFormField('youTubeId', [
            'label' => $this->translator->trans('FORM.md_write_event_blog_youTubeId', [], 'contao_default'),
            'inputType' => 'text',
            'eval' => self::getFormFieldConfig('youTubeId'),
            'value' => (string) $blog->youTubeId,
        ]);

        // Let's add  a submit button
        $form->addFormField('submitEventReportTextFormBtn', [
            'label' => $this->translator->trans('FORM.md_write_event_blog_submit', [], 'contao_default'),
            'inputType' => 'submit',
        ]);

        // Bind model
        $form->setBoundModel($blog);

        // validate() also checks whether the form has been submitted
        if ($form->validate() && $inputAdapter->post('FORM_SUBMIT') === $form->getFormId()) {
            $blog->dateAdded = time();
            $blog->title = (string) $form->getWidget('title')->value;
            $blog->text = (string) $form->getWidget('text')->value;
            $blog->youTubeId = $form->getWidget('youTubeId')->value;
            $blog->tourWaypoints = (string) $form->getWidget('tourWaypoints')->value;
            $blog->tourProfile = (string) $form->getWidget('tourProfile')->value;
            $blog->tourTechDifficulty = (string) $form->getWidget('tourTechDifficulty')->value;
            $blog->tourHighlights = (string) $form->getWidget('tourHighlights')->value;
            $blog->tourPublicTransportInfo = (string) $form->getWidget('tourPublicTransportInfo')->value;
            $blog->save();

            $hasErrors = false;

            // Check mandatory fields
            if ('' === $form->getWidget('text')->value) {
                $form->getWidget('text')->addError($this->translator->trans('ERR.md_write_event_blog_writeSomethingAboutTheEvent', [], 'contao_default'));
                $hasErrors = true;
            }

            // Reload page
            if (!$hasErrors) {
                $controllerAdapter->reload();
            }
        }

        // Add some Vue.js attributes to the form widgets
        $this->addAttributesToFormWidgets($form);

        return $form->generate();
    }

    private function getTourTitle(CalendarEventsBlogModel $blog): string
    {
        $calendarEventsModelAdapter = $this->framework->getAdapter(CalendarEventsModel::class);
        $stringUtilAdapter = $this->framework->getAdapter(StringUtil::class);

        if (!empty($blog->title)) {
            return $blog->title;
        }

        $event = $calendarEventsModelAdapter->findById($blog->eventId);

        if (null !== $event) {
            return '' !== $event->title ? $stringUtilAdapter->substr($event->title, self::getFormFieldConfig('title')['maxlength']) : '';
        }

        return '';
    }

    private function getTourWaypoints(CalendarEventsBlogModel $blog): string
    {
        $calendarEventsModelAdapter = $this->framework->getAdapter(CalendarEventsModel::class);
        $stringUtilAdapter = $this->framework->getAdapter(StringUtil::class);

        if (!empty($blog->tourWaypoints)) {
            return $blog->tourWaypoints;
        }

        $event = $calendarEventsModelAdapter->findById($blog->eventId);

        if (null !== $event) {
            $maxLength = self::getFormFieldConfig('tourWaypoints')['maxlength'];

            return !empty($event->tourDetailText) ? $stringUtilAdapter->substr($event->tourDetailText, $maxLength) : '';
        }

        return '';
    }

    private function getTourProfile(CalendarEventsBlogModel $blog): string
    {
        $calendarEventsModelAdapter = $this->framework->getAdapter(CalendarEventsModel::class);

        if (!empty($blog->tourProfile)) {
            return $blog->tourProfile;
        }

        $event = $calendarEventsModelAdapter->findById($blog->eventId);

        if (null !== $event) {
            $items = $this->calendarEventsUtil->getTourProfileAsArray($event);

            return implode("\r\n", $items);
        }

        return '';
    }

    private function getTourTechDifficulties(CalendarEventsBlogModel $blog): string
    {
        $calendarEventsModelAdapter = $this->framework->getAdapter(CalendarEventsModel::class);

        if (!empty($blog->tourTechDifficulty)) {
            return $blog->tourTechDifficulty;
        }

        $event = $calendarEventsModelAdapter->findById($blog->eventId);

        if (null !== $event) {
            $items = $this->calendarEventsUtil->getTourTechDifficultiesAsArray($event);

            if (empty($items)) {
                return $this->translator->trans('ERR.md_write_event_blog_notSpecified', [], 'contao_default');
            }

            return implode("\r\n", $items);
        }

        return '';
    }

    private function addAttributesToFormWidgets(Form $form): void
    {
        $widgetNames = ['title', 'text', 'tourWaypoints'];

        foreach ($widgetNames as $widgetName) {
            $form->getWidget($widgetName)->addAttribute('data-character-limit-indicator', self::getFormFieldConfig($widgetName)['maxlength']);
        }
    }

    /**
     * @throws \Exception
     */
    private function generatePictureUploadForm(CalendarEventsBlogModel $blog, ContentModel $contentModel): string
    {
        /** @var Controller $controllerAdapter */
        $controllerAdapter = $this->framework->getAdapter(Controller::class);

        /** @var Input $inputAdapter */
        $inputAdapter = $this->framework->getAdapter(Input::class);

        /** @var Message $messageAdapter */
        $messageAdapter = $this->framework->getAdapter(Message::class);

        /** @var Dbafs $dbafsAdapter */
        $dbafsAdapter = $this->framework->getAdapter(Dbafs::class);

        $logger = System::getContainer()->get('monolog.logger.contao');

        $filesystem = new Filesystem();

        $targetDir = Path::join($this->projectDir, $this->eventBlogAssetDir, (string) $blog->id);

        if (!is_dir($targetDir)) {
            $filesystem->mkdir($targetDir);
        }

        $dbafsAdapter->addResource(Path::makeRelative($targetDir, $this->projectDir));

        if (!is_dir($targetDir)) {
            throw new \Exception($this->translator->trans('ERR.md_write_event_blog_uploadDirNotFound', [], 'contao_default'));
        }

        $form = new Form(
            'form-event-blog-picture-upload',
            'POST',
        );

        $uri = $this->requestStack->getCurrentRequest()->getUri();
        $form->setAction($uri);

        $allowedExtensions = ['jpg', 'JPG', 'jpeg', 'JPEG'];

        // Add the Filepond uploader to the form
        $form->addFormField('fileUpload', [
            'label' => $this->translator->trans('FORM.md_write_event_blog_imageUpload', [], 'contao_default'),
            'inputType' => FilepondFrontendWidget::TYPE,
            'eval' => [
                'chunkUploads' => false,
                'chunkSize' => 3000000,
                'maxlength' => $contentModel->eventBlogMaxImageFileSize,
                'maxImageWidth' => max($contentModel->eventBlogMaxImageWidth, $contentModel->eventBlogMaxImageHeight), // The client accepts images up to 10000px wide
                'maxImageHeight' => max($contentModel->eventBlogMaxImageWidth, $contentModel->eventBlogMaxImageHeight), // The client accepts images up to 10000px high
                'extensions' => implode(',', $allowedExtensions),
                'storeFile' => false, // We will store the file manually
                'addToDbafs' => false,
                'multiple' => true,
                'mSize' => 0, // infinite
                // Enable client side image resizing
                'imgResize' => true,
                'imgResizeBrowser' => true,
                'imgResizeWidth' => max($contentModel->eventBlogMaxImageWidth, $contentModel->eventBlogMaxImageHeight),
                'imgResizeHeight' => max($contentModel->eventBlogMaxImageWidth, $contentModel->eventBlogMaxImageHeight),
                'imgResizeModeBrowser' => 'contain',
                'imgResizeUpscaleBrowser' => false,
            ],
        ]);

        // Add the submit button to the form
        $form->addFormField('submitImageUploadFormBtn', [
            'label' => $this->translator->trans('FORM.md_write_event_blog_addImagesToBlog', [], 'contao_default'),
            'inputType' => 'submit',
        ]);

        // validate() also checks whether the form has been submitted
        if ($form->validate() && $inputAdapter->post('FORM_SUBMIT') === $form->getFormId() && $inputAdapter->post('fileUpload')) {
            // $_POST['fileUpload'] will contain the transfer keys
            $transferKeys = (array) $inputAdapter->post('fileUpload');
            $transferKeys = array_map('base64_decode', $transferKeys);

            // Filter empty/invalid values
            $transferKeys = array_filter($transferKeys, static fn ($value) => !empty($value) && \is_string($value) && 0 === strrpos($value, 'filepond_'));

            $uploadDirs = array_map(fn ($transferKey) => Path::join($this->projectDir, $this->tmpPath, $transferKey), $transferKeys);

            if (empty($uploadDirs)) {
                $messageAdapter->addInfo(
                    $this->translator->trans(
                        'ERR.md_write_event_noValidImagesSelectedForUpload',
                        [],
                        'contao_default',
                    ),
                );

                $controllerAdapter->reload();
            }

            $finder = new Finder();
            $files = $finder
                ->in($uploadDirs)
                ->files()
                ->ignoreDotFiles(true)
                // allow *.jpg, *.JPG, *.jpeg, *.JPEG
                ->name(array_map(static fn ($value) => '*.'.$value, $allowedExtensions))
            ;

            if (!$files->hasResults()) {
                $messageAdapter->addInfo(
                    $this->translator->trans(
                        'ERR.md_write_event_noValidImagesSelectedForUpload',
                        [],
                        'contao_default',
                    ),
                );

                $controllerAdapter->reload();
            }

            foreach ($files as $file) {
                $this->connection->beginTransaction();

                try {
                    // Validate upload
                    $this->imageUploadValidator->validateFileExists($file);
                    $this->imageUploadValidator->validateImageDimensions($file, $contentModel->eventBlogMaxImageWidth, $contentModel->eventBlogMaxImageHeight);
                    $this->imageUploadValidator->validateSize($file, $contentModel->eventBlogMaxImageFileSize);

                    // Move file to the target directory, add meta information to the image and append the image to the event blog gallery.
                    $filesModel = $this->imageUploadHandler->moveToTarget($file, $blog, $targetDir);

                    $this->imageUploadHandler->addMetaData($filesModel, $this->user, $this->page);
                    $this->imageUploadHandler->addUploadedImageToGallery($filesModel, $blog);

                    $messageAdapter->addInfo(
                        $this->translator->trans(
                            'FORM.md_write_event_confirmImageUploadSuccessful',
                            [$file->getFilename()],
                            'contao_default',
                        ),
                    );
                } catch (ImageUploadException $exception) {
                    $logger?->log(
                        LogLevel::ERROR,
                        $exception->getMessage(),
                        ['contao' => new ContaoContext(__METHOD__, 'EVENT STORY PICTURE UPLOAD')],
                    );

                    $messageAdapter->addError($exception->getTranslatableText());

                    $this->connection->rollBack();
                    continue;
                } catch (\Exception $exception) {
                    $logger?->log(
                        LogLevel::ERROR,
                        $exception->getMessage(),
                        ['contao' => new ContaoContext(__METHOD__, 'EVENT STORY PICTURE UPLOAD')],
                    );

                    $messageAdapter->addError($this->translator->trans('ERR.md_write_event_blog_generalUploadError', [], 'contao_default'));

                    $this->connection->rollBack();
                    continue;
                }

                $this->connection->commit();

                // Log
                $logMessage = \sprintf('User with username %s has uploaded a new picture ("%s").', $this->user->username, $filesModel->path);
                $logger?->log(LogLevel::INFO, $logMessage, ['contao' => new ContaoContext(__METHOD__, 'EVENT STORY PICTURE UPLOAD')]);
            }

            $controllerAdapter->reload();
        }

        return $form->generate();
    }

    private function getPreviewLink(CalendarEventsBlogModel $blog, ContentModel $contentModel): string
    {
        /** @var PageModel $pageModelAdapter */
        $pageModelAdapter = $this->framework->getAdapter(PageModel::class);

        /** @var StringUtil $stringUtilAdapter */
        $stringUtilAdapter = $this->framework->getAdapter(StringUtil::class);

        // Generate frontend preview link
        $previewLink = '';

        if ($contentModel->eventBlogReaderPage > 0) {
            $readerPage = $pageModelAdapter->findById($contentModel->eventBlogReaderPage);

            if (null !== $readerPage) {
                $previewLink = $stringUtilAdapter->ampersand($readerPage->getAbsoluteUrl('/'.$blog->id));
                $previewLink = $this->urlParser->addQueryString('securityToken='.$blog->securityToken, $previewLink);
            }
        }

        return $previewLink;
    }

    private function validateImageUploads(CalendarEventsBlogModel $blog): bool
    {
        /** @var StringUtil $stringUtilAdapter */
        $stringUtilAdapter = $this->framework->getAdapter(StringUtil::class);

        /** @var FilesModel $filesModelAdapter */
        $filesModelAdapter = $this->framework->getAdapter(FilesModel::class);

        // Check for a valid photographer name an existing image legends
        if (!empty($blog->multiSRC) && !empty($stringUtilAdapter->deserialize($blog->multiSRC, true))) {
            $imageUuids = $stringUtilAdapter->deserialize($blog->multiSRC, true);
            $fileModels = $filesModelAdapter->findMultipleByUuids($imageUuids);

            if (null !== $fileModels) {
                $isCaptionMissing = false;
                $isPhotographerMissing = false;

                while ($fileModels->next()) {
                    $meta = $stringUtilAdapter->deserialize($fileModels->meta, true);

                    if (!isset($meta[$this->locale]['caption']) || '' === $meta[$this->locale]['caption']) {
                        $isCaptionMissing = true;
                    }

                    if (!isset($meta[$this->locale]['photographer']) || '' === $meta[$this->locale]['photographer']) {
                        $isPhotographerMissing = true;
                    }
                }

                if ($isCaptionMissing || $isPhotographerMissing) {
                    return false;
                }
            }
        }

        return true;
    }

    /**
     * Add messages from session to template.
     */
    private function addMessagesToTemplate(FragmentTemplate $template): void
    {
        // Set adapters
        $messageAdapter = $this->framework->getAdapter(Message::class);

        $template->set('hasInfoMessage', false);
        $template->set('hasErrorMessage', false);

        $flashBag = $this->requestStack->getCurrentRequest()->getSession()->getFlashBag();

        if ($messageAdapter->hasInfo()) {
            $template->set('hasInfoMessage', true);
            $infoMessages = $flashBag->get('contao.FE.info');

            $template->set('infoMessage', $infoMessages[0]);
            $template->set('infoMessages', $infoMessages);
        }

        if ($messageAdapter->hasError()) {
            $template->set('hasErrorMessage', true);
            $errorMessages = $flashBag->get('contao.FE.error');

            $template->set('errorMessage', $errorMessages[0]);
            $template->set('errorMessages', $errorMessages);
        }

        $messageAdapter->reset();
    }
}
