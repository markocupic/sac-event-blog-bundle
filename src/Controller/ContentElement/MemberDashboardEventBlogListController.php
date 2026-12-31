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
use Contao\Config;
use Contao\ContentModel;
use Contao\Controller;
use Contao\CoreBundle\Controller\ContentElement\AbstractContentElementController;
use Contao\CoreBundle\DependencyInjection\Attribute\AsContentElement;
use Contao\CoreBundle\Framework\ContaoFramework;
use Contao\CoreBundle\Routing\ScopeMatcher;
use Contao\CoreBundle\Twig\FragmentTemplate;
use Contao\Database;
use Contao\Date;
use Contao\Environment;
use Contao\FrontendUser;
use Contao\Input;
use Contao\Message;
use Contao\PageModel;
use Contao\Validator;
use Markocupic\SacEventToolBundle\Model\CalendarEventsMemberModel;
use Markocupic\SacEventToolBundle\Util\CalendarEventsUtil;
use Symfony\Bundle\SecurityBundle\Security;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Exception\UnauthorizedHttpException;
use Symfony\Contracts\Translation\TranslatorInterface;

#[AsContentElement(MemberDashboardEventBlogListController::TYPE, category: 'sac_event_blog')]
class MemberDashboardEventBlogListController extends AbstractContentElementController
{
    public const string TYPE = 'member_dashboard_event_blog_list';

    protected FrontendUser|null $user = null;

    public function __construct(
        private readonly CalendarEventsUtil $calendarEventsUtil,
        private readonly ContaoFramework $framework,
        private readonly ScopeMatcher $scopeMatcher,
        private readonly Security $security,
        private readonly TranslatorInterface $translator,
        private readonly UrlParser $urlParser,
    ) {
        // Get logged in member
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
            }
        }

        return parent::__invoke($request, $model, $section, $classes);
    }

    protected function getResponse(FragmentTemplate $template, ContentModel $model, Request $request): Response
    {
        // Do not allow for not authorized users
        if (null === $this->user) {
            throw new UnauthorizedHttpException('Not authorized. Please log in as frontend user.');
        }

        // Set adapters
        $messageAdapter = $this->framework->getAdapter(Message::class);
        $validatorAdapter = $this->framework->getAdapter(Validator::class);

        // Handle messages
        if (empty($this->user->email) || !$validatorAdapter->isEmail($this->user->email)) {
            $messageAdapter->addInfo($this->translator->trans('ERR.md_write_event_blog_emailAddressNotFound', [], 'contao_default'));
        }

        // Get the time span for creating a new event blog
        $template->set('eventBlogTimeSpanForCreatingNew', $model->eventBlogTimeSpanForCreatingNew);

        // Add messages to template
        $this->addMessagesToTemplate($request, $template);

        $form = $this->generateCreateNewEventBlogForm($model);
        $template->set('newEventBlogForm', $form->generate());

        // Get event report list
        $template->set('arrEventBlogs', $this->getEventBlogs($model));

        return $template->getResponse();
    }

    private function getEventBlogs(ContentModel $model): array
    {
        // Adapters
        $calendarEventsModelAdapter = $this->framework->getAdapter(CalendarEventsModel::class);
        $dateAdapter = $this->framework->getAdapter(Date::class);
        $configAdapter = $this->framework->getAdapter(Config::class);
        $databaseAdapter = $this->framework->getAdapter(Database::class);
        $pageModelAdapter = $this->framework->getAdapter(PageModel::class);

        $eventBlogs = [];

        if (null !== $this->user) {
            // Event blogs
            $blogResult = $databaseAdapter->getInstance()
                ->prepare('SELECT * FROM tl_calendar_events_blog WHERE sacMemberId = ? ORDER BY eventStartDate DESC')
                ->execute($this->user->sacMemberId)
            ;

            while ($blogResult->next()) {
                $eventBlog = $blogResult->row();

                // Defaults
                $eventBlog['date'] = $dateAdapter->parse($configAdapter->get('dateFormat'), $blogResult->eventStartDate);
                $eventBlog['canEditBlog'] = false;
                $eventBlog['blogLink'] = '';

                // Check if the event blog is still editable
                if ($blogResult->eventEndDate + $model->eventBlogTimeSpanForCreatingNew * 24 * 60 * 60 > time()) {
                    if ('1' === $blogResult->publishState) {
                        $eventBlog['canEditBlog'] = true;
                    }
                }

                // Check if event still exists
                if (($event = $calendarEventsModelAdapter->findById($blogResult->eventId)) !== null) {
                    // Overwrite date if event still exists in tl_calendar_events
                    $eventBlog['date'] = $this->calendarEventsUtil->getEventPeriod($event, $configAdapter->get('dateFormat'), false);
                    $formPage = $pageModelAdapter->findById($model->eventBlogFormJumpTo);

                    if (null !== $formPage) {
                        $eventBlog['blogLink'] = $this->urlParser->addQueryString('eventId='.$blogResult->eventId, $formPage->getFrontendUrl());
                    }
                }

                $eventBlogs[] = $eventBlog;
            }
        }

        return $eventBlogs;
    }

    private function generateCreateNewEventBlogForm(ContentModel $model): Form
    {
        // Adapters
        $calendarEventsMemberModelAdapter = $this->framework->getAdapter(CalendarEventsMemberModel::class);
        $environmentAdapter = $this->framework->getAdapter(Environment::class);
        $controllerAdapter = $this->framework->getAdapter(Controller::class);
        $inputAdapter = $this->framework->getAdapter(Input::class);
        $pageModelAdapter = $this->framework->getAdapter(PageModel::class);

        $form = new Form(
            'form-create-new-event-blog',
            'POST',
        );

        $form->setAction($environmentAdapter->get('uri'));

        $eventOptions = [];
        $minStartDate = $model->eventBlogTimeSpanForCreatingNew > 0 ? time() - $model->eventBlogTimeSpanForCreatingNew * 24 * 3600 : time();

        $queryOptions = [
            'startTstamp' => $minStartDate,
            'endTstamp' => time(),
            'blnInstructorRole' => true,
            'blnShowEventsWithParticipationOnly' => true,
        ];

        $registrations = $calendarEventsMemberModelAdapter->findEventsByMemberId($this->user->id, $queryOptions);

        if (!empty($registrations)) {
            foreach ($registrations as $registration) {
                if (null !== $registration['objEvent']) {
                    $event = $registration['objEvent'];
                    $eventOptions[$registration['id']] = $event->title;
                }
            }
        }

        // Now let's add form fields:
        $form->addFormField('event', [
            'label' => 'Tourenbericht zu einem Event erstellen',
            'inputType' => 'select',
            'options' => $eventOptions,
            'eval' => ['mandatory' => true, 'includeBlankOption' => true, 'blankOptionLabel' => 'Bitte auswählen...'],
        ]);

        // Let's add  a submit button
        $form->addFormField('submit', [
            'label' => 'Weiter',
            'inputType' => 'submit',
        ]);

        if ($form->validate()) {
            // Redirect to the page with the event report form
            if ('form-create-new-event-blog' === $inputAdapter->post('FORM_SUBMIT')) {
                $href = '';
                $eventWidget = $form->getWidget('event');
                $formPage = $pageModelAdapter->findById($model->eventBlogFormJumpTo);

                if (null !== $formPage) {
                    $href = $this->urlParser->addQueryString('eventId='.$eventWidget->value, $formPage->getFrontendUrl());
                }

                $controllerAdapter->redirect($href);
            }
        }

        return $form;
    }

    /**
     * Add messages from session to template.
     */
    private function addMessagesToTemplate(Request $request, FragmentTemplate $template): void
    {
        // Adapters
        $messageAdapter = $this->framework->getAdapter(Message::class);

        $session = $request->getSession();

        if ($messageAdapter->hasInfo()) {
            $template->set('hasInfoMessage', true);
            $messages = $session->getFlashBag()->get('contao.FE.info');
            $template->set('infoMessage', $messages[0]);
        }

        if ($messageAdapter->hasError()) {
            $template->set('hasErrorMessage', true);
            $messages = $session->getFlashBag()->get('contao.FE.error');

            $template->set('errorMessage', $messages[0]);
            $template->set('errorMessages', $messages);
        }

        $messageAdapter->reset();
    }
}
