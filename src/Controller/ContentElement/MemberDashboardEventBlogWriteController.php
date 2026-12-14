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
        $arrFormFieldConfig = [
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

        return $arrFormFieldConfig[$fieldName];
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

        $objEvent = $calendarEventsModelAdapter->findById($inputAdapter->get('eventId'));

        if (null === $objEvent) {
            $template->set('showDashboard', false);
            $messageAdapter->addError($this->translator->trans('ERR.md_write_event_blog_eventNotFound', [$inputAdapter->get('eventId')], 'contao_default'));

            $this->addMessagesToTemplate($template);

            return $template->getResponse();
        }

        // Check if blog already exists
        $objBlog = CalendarEventsBlogModel::findOneBySacMemberIdAndEventId($this->user->sacMemberId, $objEvent->id);

        if (null === $objBlog) {
            if ($objEvent->endDate + $model->eventBlogTimeSpanForCreatingNew * 24 * 60 * 60 < time()) {
                // Do not allow blogging for old events
                $template->set('showDashboard', false);
                $messageAdapter->addError($this->translator->trans('ERR.md_write_event_blog_createBlogDeadlineExpired', [], 'contao_default'));

                $this->addMessagesToTemplate($template);

                return $template->getResponse();
            }

            if (!$messageAdapter->hasError()) {
                $blnAllow = false;
                $intStartDateMin = $model->eventBlogTimeSpanForCreatingNew > 0 ? time() - $model->eventBlogTimeSpanForCreatingNew * 24 * 3600 : time();

                $options = [
                    'startTstamp' => $intStartDateMin,
                    'endTstamp' => time(),
                    'blnInstructorRole' => true,
                    'blnShowEventsWithParticipationOnly' => true,
                ];

                $arrAllowedEvents = $calendarEventsMemberModelAdapter->findEventsByMemberId($this->user->id, $options);

                foreach ($arrAllowedEvents as $allowedEvent) {
                    if ((int) $allowedEvent['id'] === (int) $inputAdapter->get('eventId')) {
                        $blnAllow = true;
                    }
                }

                // User has not participated on the event neither as guide nor as participant and is not allowed to write a report
                if (!$blnAllow) {
                    $template->set('showDashboard', false);
                    $messageAdapter->addError($this->translator->trans('ERR.md_write_event_blog_writingPermissionDenied', [], 'contao_default'));

                    $this->addMessagesToTemplate($template);

                    return $template->getResponse();
                }
            }

            // Create new
            $aDates = [];
            $arrDates = $stringUtilAdapter->deserialize($objEvent->eventDates, true);

            foreach ($arrDates as $arrDate) {
                $aDates[] = $arrDate['new_repeat'];
            }

            $set = [
                'title' => $objEvent->title,
                'eventTitle' => $objEvent->title,
                'eventSubstitutionText' => EventExecutionState::STATE_NOT_EXECUTED_LIKE_PREDICTED === $objEvent->executionState && '' !== $objEvent->eventSubstitutionText ? $stringUtilAdapter->substr($objEvent->eventSubstitutionText, 128) : '',
                'eventStartDate' => $objEvent->startDate,
                'eventEndDate' => $objEvent->endDate,
                'organizers' => $objEvent->organizers,
                'eventDates' => serialize($aDates),
                'authorName' => $this->user->firstname.' '.$this->user->lastname,
                // tl_member.sacMemberId is NULL if the member has no SAC member id
                'sacMemberId' => (int) $this->user->sacMemberId,
                'eventId' => $inputAdapter->get('eventId'),
                'tstamp' => time(),
                'dateAdded' => time(),
            ];

            $affected = $this->connection->insert('tl_calendar_events_blog', $set);

            // Set security token for the frontend preview.
            if ($affected) {
                $insertId = $this->connection->lastInsertId();

                $set = [
                    'securityToken' => md5((string) random_int(100000000, 999999999)).$insertId,
                ];

                $this->connection->update('tl_calendar_events_blog', $set, ['id' => $insertId]);

                $objBlog = $calendarEventsBlogModelAdapter->findById($insertId);
            }
        }

        if (empty($objBlog)) {
            throw new \Exception('Blog model not found.');
        }

        $template->set('request_token', $this->contaoCsrfTokenManager->getDefaultTokenValue());
        $template->set('event', $objEvent->row);
        $template->set('eventId', $objEvent->id);
        $template->set('eventName', $objEvent->title);
        $template->set('executionState', $objEvent->executionState);
        $template->set('eventSubstitutionText', $objEvent->eventSubstitutionText);
        $template->set('youTubeId', $objBlog->youTubeId);
        $template->set('text', $objBlog->text);
        $template->set('title', $objBlog->title);
        $template->set('publishState', (int) $objBlog->publishState);
        $template->set('eventPeriod', $this->calendarEventsUtil->getEventPeriod($objEvent));

        // Get the gallery
        $template->set('images', $this->getGalleryImages($objBlog));

        if ('' !== $objBlog->tourWaypoints) {
            $template->set('tourWaypoints', nl2br((string) $objBlog->tourWaypoints));
        }

        if ('' !== $objBlog->tourProfile) {
            $template->set('tourProfile', nl2br((string) $objBlog->tourProfile));
        }

        if ('' !== $objBlog->tourTechDifficulty) {
            $template->set('tourTechDifficulty', nl2br((string) $objBlog->tourTechDifficulty));
        }

        if ('' !== $objBlog->tourHighlights) {
            $template->set('tourHighlights', nl2br((string) $objBlog->tourHighlights));
        }

        if ('' !== $objBlog->tourPublicTransportInfo) {
            $template->set('tourPublicTransportInfo', nl2br((string) $objBlog->tourPublicTransportInfo));
        }

        // Generate forms
        $template->set('objEventBlogTextAndYoutubeForm', $this->generateTextAndYoutubeForm($objBlog));
        $template->set('objEventBlogImageUploadForm', $this->generatePictureUploadForm($objBlog, $model));

        // Image dimension and max upload file size restrictions
        $template->set('maxImageWidth', $model->eventBlogMaxImageWidth);
        $template->set('maxImageHeight', $model->eventBlogMaxImageHeight);
        $template->set('maxImageFileSize', $model->eventBlogMaxImageFileSize);

        // Get the preview link
        $template->set('previewLink', $this->getPreviewLink($objBlog, $model));

        // Twig callable
        $template->set('binToUuid', static fn (string $uuid): string => StringUtil::binToUuid($uuid));

        // Check if all images are labeled with a legend and a photographer name
        if (PublishState::STILL_IN_PROGRESS === (int) $objBlog->publishState) {
            if (!$this->validateImageUploads($objBlog)) {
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
    private function getGalleryImages(CalendarEventsBlogModel $objBlog): array
    {
        /** @var Validator $validatorAdapter */
        $validatorAdapter = $this->framework->getAdapter(Validator::class);

        /** @var StringUtil $stringUtilAdapter */
        $stringUtilAdapter = $this->framework->getAdapter(StringUtil::class);

        /** @var FilesModel $filesModelAdapter */
        $filesModelAdapter = $this->framework->getAdapter(FilesModel::class);

        $images = [];
        $arrMultiSRC = $stringUtilAdapter->deserialize($objBlog->multiSRC, true);

        foreach ($arrMultiSRC as $uuid) {
            if ($validatorAdapter->isUuid($uuid)) {
                $objFiles = $filesModelAdapter->findByUuid($uuid);

                if (null !== $objFiles) {
                    if (is_file($this->projectDir.'/'.$objFiles->path)) {
                        $objFile = new File($objFiles->path);

                        if ($objFile->isImage) {
                            $arrMeta = $stringUtilAdapter->deserialize($objFiles->meta, true);

                            $images[] = [
                                'id' => $objFiles->id,
                                'path' => $objFiles->path,
                                'uuid' => $objFiles->uuid,
                                'name' => $objFile->basename,
                                'singleSRC' => $objFiles->path,
                                'title' => $stringUtilAdapter->specialchars($objFile->basename),
                                'filesModel' => $objFiles->current(),
                                'caption' => $arrMeta[$this->locale]['caption'] ?? '',
                                'photographer' => $arrMeta[$this->locale]['photographer'] ?? '',
                                'alt' => $arrMeta[$this->locale]['alt'] ?? '',
                            ];
                        }
                    }
                }
            }
        }

        return array_values($images);
    }

    private function generateTextAndYoutubeForm(CalendarEventsBlogModel $objEventBlogModel): string
    {
        /** @var Controller $controllerAdapter */
        $controllerAdapter = $this->framework->getAdapter(Controller::class);

        /** @var Input $inputAdapter */
        $inputAdapter = $this->framework->getAdapter(Input::class);

        $objForm = new Form(
            'form-event-blog-text-and-youTube',
            'POST',
        );

        $uri = $this->requestStack->getCurrentRequest()->getUri();
        $objForm->setAction($uri);

        // Title
        $objForm->addFormField('title', [
            'label' => $this->translator->trans('FORM.md_write_event_blog_title', [], 'contao_default'),
            'inputType' => 'text',
            'eval' => self::getFormFieldConfig('title'),
            'value' => $this->getTourTitle($objEventBlogModel),
        ]);

        // Text
        $objForm->addFormField('text', [
            'label' => $this->translator->trans('FORM.md_write_event_blog_text', [self::getFormFieldConfig('text')['maxlength']], 'contao_default'),
            'inputType' => 'textarea',
            'eval' => self::getFormFieldConfig('text'),
            'value' => (string) $objEventBlogModel->text,
        ]);

        $objForm->getWidget('text')->addAttribute('data-maxlength', self::getFormFieldConfig('text')['maxlength']);

        // Tour waypoints
        $objForm->addFormField('tourWaypoints', [
            'label' => $this->translator->trans('FORM.md_write_event_blog_tourWaypoints', [], 'contao_default'),
            'inputType' => 'textarea',
            'eval' => self::getFormFieldConfig('tourWaypoints'),
            'value' => $this->getTourWaypoints($objEventBlogModel),
        ]);

        // Tour profile
        $objForm->addFormField('tourProfile', [
            'label' => $this->translator->trans('FORM.md_write_event_blog_tourProfile', [], 'contao_default'),
            'inputType' => 'textarea',
            'eval' => self::getFormFieldConfig('tourProfile'),
            'value' => $this->getTourProfile($objEventBlogModel),
        ]);

        // Tour difficulties
        $objForm->addFormField('tourTechDifficulty', [
            'label' => $this->translator->trans('FORM.md_write_event_blog_tourTechDifficulty', [], 'contao_default'),
            'inputType' => 'textarea',
            'eval' => self::getFormFieldConfig('tourTechDifficulty'),
            'value' => $this->getTourTechDifficulties($objEventBlogModel),
        ]);

        // Tour highlights (not mandatory)
        $objForm->addFormField('tourHighlights', [
            'label' => $this->translator->trans('FORM.md_write_event_blog_tourHighlights', [], 'contao_default'),
            'inputType' => 'textarea',
            'eval' => self::getFormFieldConfig('tourHighlights'),
            'value' => (string) $objEventBlogModel->tourHighlights,
        ]);

        // Tour public transport info
        $objForm->addFormField('tourPublicTransportInfo', [
            'label' => $this->translator->trans('FORM.md_write_event_blog_tourPublicTransportInfo', [], 'contao_default'),
            'inputType' => 'textarea',
            'eval' => self::getFormFieldConfig('tourPublicTransportInfo'),
            'value' => (string) $objEventBlogModel->tourPublicTransportInfo,
        ]);

        // YouTube ID
        $objForm->addFormField('youTubeId', [
            'label' => $this->translator->trans('FORM.md_write_event_blog_youTubeId', [], 'contao_default'),
            'inputType' => 'text',
            'eval' => self::getFormFieldConfig('youTubeId'),
            'value' => (string) $objEventBlogModel->youTubeId,
        ]);

        // Let's add  a submit button
        $objForm->addFormField('submitEventReportTextFormBtn', [
            'label' => $this->translator->trans('FORM.md_write_event_blog_submit', [], 'contao_default'),
            'inputType' => 'submit',
        ]);

        // Bind model
        $objForm->setBoundModel($objEventBlogModel);

        // validate() also checks whether the form has been submitted
        if ($objForm->validate() && $inputAdapter->post('FORM_SUBMIT') === $objForm->getFormId()) {
            $objEventBlogModel->dateAdded = time();
            $objEventBlogModel->title = (string) $objForm->getWidget('title')->value;
            $objEventBlogModel->text = (string) $objForm->getWidget('text')->value;
            $objEventBlogModel->youTubeId = $objForm->getWidget('youTubeId')->value;
            $objEventBlogModel->tourWaypoints = (string) $objForm->getWidget('tourWaypoints')->value;
            $objEventBlogModel->tourProfile = (string) $objForm->getWidget('tourProfile')->value;
            $objEventBlogModel->tourTechDifficulty = (string) $objForm->getWidget('tourTechDifficulty')->value;
            $objEventBlogModel->tourHighlights = (string) $objForm->getWidget('tourHighlights')->value;
            $objEventBlogModel->tourPublicTransportInfo = (string) $objForm->getWidget('tourPublicTransportInfo')->value;
            $objEventBlogModel->save();

            $hasErrors = false;

            // Check mandatory fields
            if ('' === $objForm->getWidget('text')->value) {
                $objForm->getWidget('text')->addError($this->translator->trans('ERR.md_write_event_blog_writeSomethingAboutTheEvent', [], 'contao_default'));
                $hasErrors = true;
            }

            // Reload page
            if (!$hasErrors) {
                $controllerAdapter->reload();
            }
        }

        // Add some Vue.js attributes to the form widgets
        $this->addAttributesToFormWidgets($objForm);

        return $objForm->generate();
    }

    private function getTourTitle(CalendarEventsBlogModel $objEventBlogModel): string
    {
        $calendarEventsModelAdapter = $this->framework->getAdapter(CalendarEventsModel::class);
        $stringUtilAdapter = $this->framework->getAdapter(StringUtil::class);

        if (!empty($objEventBlogModel->title)) {
            return $objEventBlogModel->title;
        }

        $objEvent = $calendarEventsModelAdapter->findById($objEventBlogModel->eventId);

        if (null !== $objEvent) {
            return '' !== $objEvent->title ? $stringUtilAdapter->substr($objEvent->title, self::getFormFieldConfig('title')['maxlength']) : '';
        }

        return '';
    }

    private function getTourWaypoints(CalendarEventsBlogModel $objEventBlogModel): string
    {
        $calendarEventsModelAdapter = $this->framework->getAdapter(CalendarEventsModel::class);
        $stringUtilAdapter = $this->framework->getAdapter(StringUtil::class);

        if (!empty($objEventBlogModel->tourWaypoints)) {
            return $objEventBlogModel->tourWaypoints;
        }

        $objEvent = $calendarEventsModelAdapter->findById($objEventBlogModel->eventId);

        if (null !== $objEvent) {
            $maxlength = self::getFormFieldConfig('tourWaypoints')['maxlength'];

            return !empty($objEvent->tourDetailText) ? $stringUtilAdapter->substr($objEvent->tourDetailText, $maxlength) : '';
        }

        return '';
    }

    private function getTourProfile(CalendarEventsBlogModel $objEventBlogModel): string
    {
        $calendarEventsModelAdapter = $this->framework->getAdapter(CalendarEventsModel::class);

        if (!empty($objEventBlogModel->tourProfile)) {
            return $objEventBlogModel->tourProfile;
        }

        $objEvent = $calendarEventsModelAdapter->findById($objEventBlogModel->eventId);

        if (null !== $objEvent) {
            $arrData = $this->calendarEventsUtil->getTourProfileAsArray($objEvent);

            return implode("\r\n", $arrData);
        }

        return '';
    }

    private function getTourTechDifficulties(CalendarEventsBlogModel $objEventBlogModel): string
    {
        $calendarEventsModelAdapter = $this->framework->getAdapter(CalendarEventsModel::class);

        if (!empty($objEventBlogModel->tourTechDifficulty)) {
            return $objEventBlogModel->tourTechDifficulty;
        }

        $objEvent = $calendarEventsModelAdapter->findById($objEventBlogModel->eventId);

        if (null !== $objEvent) {
            $arrData = $this->calendarEventsUtil->getTourTechDifficultiesAsArray($objEvent);

            if (empty($arrData)) {
                return $this->translator->trans('ERR.md_write_event_blog_notSpecified', [], 'contao_default');
            }

            return implode("\r\n", $arrData);
        }

        return '';
    }

    private function addAttributesToFormWidgets(Form $objForm): void
    {
        $widgets = ['title', 'text', 'tourWaypoints'];

        foreach ($widgets as $widgetName) {
            $objForm->getWidget($widgetName)->addAttribute('data-character-limit-indicator', self::getFormFieldConfig($widgetName)['maxlength']);
        }
    }

    /**
     * @throws \Exception
     */
    private function generatePictureUploadForm(CalendarEventsBlogModel $objEventBlogModel, ContentModel $contentModel): string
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

        $fs = new Filesystem();

        $destDir = Path::join($this->projectDir, $this->eventBlogAssetDir, (string) $objEventBlogModel->id);

        if (!is_dir($destDir)) {
            $fs->mkdir($destDir);
        }

        $dbafsAdapter->addResource(Path::makeRelative($destDir, $this->projectDir));

        if (!is_dir($destDir)) {
            throw new \Exception($this->translator->trans('ERR.md_write_event_blog_uploadDirNotFound', [], 'contao_default'));
        }

        $objForm = new Form(
            'form-event-blog-picture-upload',
            'POST',
        );

        $uri = $this->requestStack->getCurrentRequest()->getUri();
        $objForm->setAction($uri);

        $allowedExtensions = ['jpg', 'JPG', 'jpeg', 'JPEG'];

        // Add the Filepond uploader to the form
        $objForm->addFormField('fileUpload', [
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
        $objForm->addFormField('submitImageUploadFormBtn', [
            'label' => $this->translator->trans('FORM.md_write_event_blog_addImagesToBlog', [], 'contao_default'),
            'inputType' => 'submit',
        ]);

        // validate() also checks whether the form has been submitted
        if ($objForm->validate() && $inputAdapter->post('FORM_SUBMIT') === $objForm->getFormId() && $inputAdapter->post('fileUpload')) {
            // $_POST['fileUpload'] will contain the transfer keys
            $arrTransferKeys = (array) $inputAdapter->post('fileUpload');
            $arrTransferKeys = array_map('base64_decode', $arrTransferKeys);

            // Filter empty/invalid values
            $arrTransferKeys = array_filter($arrTransferKeys, static fn ($v) => !empty($v) && \is_string($v) && 0 === strrpos($v, 'filepond_'));

            $arrPaths = array_map(fn ($dir) => Path::join($this->projectDir, $this->tmpPath, $dir), $arrTransferKeys);

            if (empty($arrPaths)) {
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
                ->in($arrPaths)
                ->files()
                ->ignoreDotFiles(true)
                // allow *.jpg, *.JPG, *.jpeg, *.JPEG
                ->name(array_map(static fn ($v) => '*.'.$v, $allowedExtensions))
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
                    $objFilesModel = $this->imageUploadHandler->moveToTarget($file, $objEventBlogModel, $destDir);

                    $this->imageUploadHandler->addMetaData($objFilesModel, $this->user, $this->page);
                    $this->imageUploadHandler->addUploadedImageToGallery($objFilesModel, $objEventBlogModel);

                    $messageAdapter->addInfo(
                        $this->translator->trans(
                            'FORM.md_write_event_confirmImageUploadSuccessful',
                            [$file->getFilename()],
                            'contao_default',
                        ),
                    );
                } catch (ImageUploadException $e) {
                    $logger?->log(
                        LogLevel::ERROR,
                        $e->getMessage(),
                        ['contao' => new ContaoContext(__METHOD__, 'EVENT STORY PICTURE UPLOAD')],
                    );

                    $messageAdapter->addError($e->getTranslatableText());

                    $this->connection->rollBack();
                    continue;
                } catch (\Exception $e) {
                    $logger?->log(
                        LogLevel::ERROR,
                        $e->getMessage(),
                        ['contao' => new ContaoContext(__METHOD__, 'EVENT STORY PICTURE UPLOAD')],
                    );

                    $messageAdapter->addError($this->translator->trans('ERR.md_write_event_blog_generalUploadError', [], 'contao_default'));

                    $this->connection->rollBack();
                    continue;
                }

                $this->connection->commit();

                // Log
                $strText = \sprintf('User with username %s has uploaded a new picture ("%s").', $this->user->username, $objFilesModel->path);
                $logger?->log(LogLevel::INFO, $strText, ['contao' => new ContaoContext(__METHOD__, 'EVENT STORY PICTURE UPLOAD')]);
            }

            $controllerAdapter->reload();
        }

        return $objForm->generate();
    }

    private function getPreviewLink(CalendarEventsBlogModel $objBlog, ContentModel $objContent): string
    {
        /** @var PageModel $pageModelAdapter */
        $pageModelAdapter = $this->framework->getAdapter(PageModel::class);

        /** @var StringUtil $stringUtilAdapter */
        $stringUtilAdapter = $this->framework->getAdapter(StringUtil::class);

        // Generate frontend preview link
        $previewLink = '';

        if ($objContent->eventBlogReaderPage > 0) {
            $objTarget = $pageModelAdapter->findById($objContent->eventBlogReaderPage);

            if (null !== $objTarget) {
                $previewLink = $stringUtilAdapter->ampersand($objTarget->getAbsoluteUrl('/'.$objBlog->id));
                $previewLink = $this->urlParser->addQueryString('securityToken='.$objBlog->securityToken, $previewLink);
            }
        }

        return $previewLink;
    }

    private function validateImageUploads(CalendarEventsBlogModel $objBlog): bool
    {
        /** @var StringUtil $stringUtilAdapter */
        $stringUtilAdapter = $this->framework->getAdapter(StringUtil::class);

        /** @var FilesModel $filesModelAdapter */
        $filesModelAdapter = $this->framework->getAdapter(FilesModel::class);

        // Check for a valid photographer name an existing image legends
        if (!empty($objBlog->multiSRC) && !empty($stringUtilAdapter->deserialize($objBlog->multiSRC, true))) {
            $arrUuids = $stringUtilAdapter->deserialize($objBlog->multiSRC, true);
            $objFiles = $filesModelAdapter->findMultipleByUuids($arrUuids);

            if (null !== $objFiles) {
                $blnMissingLegend = false;
                $blnMissingPhotographerName = false;

                while ($objFiles->next()) {
                    $arrMeta = $stringUtilAdapter->deserialize($objFiles->meta, true);

                    if (!isset($arrMeta[$this->locale]['caption']) || '' === $arrMeta[$this->locale]['caption']) {
                        $blnMissingLegend = true;
                    }

                    if (!isset($arrMeta[$this->locale]['photographer']) || '' === $arrMeta[$this->locale]['photographer']) {
                        $blnMissingPhotographerName = true;
                    }
                }

                if ($blnMissingLegend || $blnMissingPhotographerName) {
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
            $arrInfoMsg = $flashBag->get('contao.FE.info');

            $template->set('infoMessage', $arrInfoMsg[0]);
            $template->set('infoMessages', $arrInfoMsg);
        }

        if ($messageAdapter->hasError()) {
            $template->set('hasErrorMessage', true);
            $arrErrMsg = $flashBag->get('contao.FE.error');

            $template->set('errorMessage', $arrErrMsg[0]);
            $template->set('errorMessages', $arrErrMsg);
        }

        $messageAdapter->reset();
    }
}
