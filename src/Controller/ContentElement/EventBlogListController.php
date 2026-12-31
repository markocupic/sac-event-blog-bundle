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

use Contao\Config;
use Contao\ContentModel;
use Contao\CoreBundle\Controller\ContentElement\AbstractContentElementController;
use Contao\CoreBundle\DependencyInjection\Attribute\AsContentElement;
use Contao\CoreBundle\Exception\PageNotFoundException;
use Contao\CoreBundle\Framework\ContaoFramework;
use Contao\CoreBundle\Routing\ScopeMatcher;
use Contao\CoreBundle\Twig\FragmentTemplate;
use Contao\CoreBundle\Util\LocaleUtil;
use Contao\Environment;
use Contao\FilesModel;
use Contao\MemberModel;
use Contao\Model\Collection;
use Contao\PageModel;
use Contao\Pagination;
use Contao\StringUtil;
use Contao\Validator;
use Markocupic\SacEventBlogBundle\Config\PublishState;
use Markocupic\SacEventBlogBundle\Model\CalendarEventsBlogModel;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;

#[AsContentElement(EventBlogListController::TYPE, category: 'sac_event_blog')]
class EventBlogListController extends AbstractContentElementController
{
    public const string TYPE = 'event_blog_list';

    private Collection|null $blogs = null;

    public function __construct(
        private readonly ContaoFramework $framework,
        private readonly ScopeMatcher $scopeMatcher,
        private readonly string $projectDir,
    ) {
    }

    public function __invoke(Request $request, ContentModel $model, string $section, array|null $classes = null): Response
    {
        // The element can not be rendered in the backend preview: show its name instead
        if ($this->scopeMatcher->isBackendRequest($request)) {
            return new Response('<p class="tl_gray">'.htmlspecialchars($GLOBALS['TL_LANG']['CTE'][self::TYPE][0] ?? self::TYPE).'</p>');
        }

        if ($this->scopeMatcher->isFrontendRequest($request)) {
            // Adapters
            $calendarEventsBlogModelAdapter = $this->framework->getAdapter(CalendarEventsBlogModel::class);
            $stringUtilAdapter = $this->framework->getAdapter(StringUtil::class);

            $blogIds = [];
            $options = ['order' => 'dateAdded DESC'];

            // Find all published blogs
            $publishedBlogs = $calendarEventsBlogModelAdapter->findBy(
                ['tl_calendar_events_blog.publishState = ?'],
                [PublishState::PUBLISHED],
                $options,
            );

            if (null !== $publishedBlogs) {
                while ($publishedBlogs->next()) {
                    $organizerIds = $stringUtilAdapter->deserialize($publishedBlogs->organizers, true);

                    if (\count(array_intersect($organizerIds, $stringUtilAdapter->deserialize($model->eventBlogOrganizers, true))) > 0) {
                        $blogIds[] = $publishedBlogs->id;
                    }
                }
            }

            $this->blogs = $calendarEventsBlogModelAdapter->findMultipleByIds($blogIds, $options);

            if (null === $this->blogs) {
                return new Response('', Response::HTTP_NO_CONTENT);
            }
        }

        return parent::__invoke($request, $model, $section, $classes);
    }

    protected function getResponse(FragmentTemplate $template, ContentModel $model, Request $request): Response
    {
        // Adapters
        $memberModelAdapter = $this->framework->getAdapter(MemberModel::class);
        $stringUtilAdapter = $this->framework->getAdapter(StringUtil::class);
        $configAdapter = $this->framework->getAdapter(Config::class);
        $validatorAdapter = $this->framework->getAdapter(Validator::class);
        $filesModelAdapter = $this->framework->getAdapter(FilesModel::class);
        $environmentAdapter = $this->framework->getAdapter(Environment::class);
        $pageModelAdapter = $this->framework->getAdapter(PageModel::class);

        $readerPage = null;

        if ($model->eventBlogJumpTo) {
            $readerPage = $pageModelAdapter->findById($model->eventBlogJumpTo);
        }

        $allBlogs = [];
        $blogIds = [];

        while ($this->blogs->next()) {
            $blog = $this->blogs->row();
            $blogIds[] = $blog['id'];

            // If the profile has been deleted, $author will be null!
            $author = $memberModelAdapter->findOneBySacMemberId($blog['sacMemberId']);

            $blog['author'] = null !== $author ? $author->row() : [];
            $blog['author']['model'] = $author;
            $blog['author']['name'] = null !== $author ? $author->firstname.' '.$author->lastname : $this->blogs->authorname;
            $blog['href'] = null !== $readerPage ? $stringUtilAdapter->ampersand($readerPage->getFrontendUrl('/'.$this->blogs->id)) : null;

            $imageUuids = $stringUtilAdapter->deserialize($blog['multiSRC'], true);

            // Add a random image to the list
            $blog['singleSRC'] = null;

            if (!empty($imageUuids) && \is_array($imageUuids)) {
                $randomKey = array_rand($imageUuids);
                $imageUuid = $imageUuids[$randomKey];

                if ($validatorAdapter->isUuid($imageUuid)) {
                    $file = $filesModelAdapter->findByUuid($imageUuid);

                    if (null !== $file) {
                        if (is_file($this->projectDir.'/'.$file->path)) {
                            $blog['singleSRC'] = [
                                'id' => $file->id,
                                'path' => $file->path,
                                'uuid' => $stringUtilAdapter->binToUuid($file->uuid),
                                'name' => $file->name,
                                'singleSRC' => $file->path,
                                'title' => $stringUtilAdapter->specialchars($file->name),
                                'filesModel' => $file->current(),
                            ];
                        }
                    }
                }
            }

            $allBlogs[] = $blog;
        }

        $template->set('arrBlogIds', $blogIds);

        // Prepare the pagination
        $total = \count($allBlogs);
        $limit = $total;
        $offset = 0;

        if ($model->eventBlogLimit > 0) {
            $total = min($model->eventBlogLimit, $total);
            $limit = $total;
        }

        if ($model->perPage > 0) {
            $paginationParam = 'page_e'.$model->id;

            $page = !empty($request->query->get($paginationParam)) ? $request->query->get($paginationParam) : 1;

            // Do not index or cache the page if the page number is outside the range
            if ($page < 1 || $page > max(ceil($total / $model->perPage), 1)) {
                throw new PageNotFoundException('Page not found: '.$environmentAdapter->get('uri'));
            }

            $offset = ($page - 1) * $model->perPage;
            $limit = min($model->perPage + $offset, $total);

            $pagination = new Pagination($total, $model->perPage, $configAdapter->get('maxPaginationLinks'), $paginationParam);
            $template->set('pagination', $pagination->generate(' '));
        }

        // Add blogs to the template
        $paginatedBlogs = [];

        for ($i = $offset; $i < $limit; ++$i) {
            if (!isset($allBlogs[$i]) || !\is_array($allBlogs[$i])) {
                continue;
            }

            $paginatedBlogs[] = $allBlogs[$i];
        }

        $template->set('blogs', $paginatedBlogs);
        $template->set('language', LocaleUtil::formatAsLanguageTag($request->getLocale()));
        $template->set('isAjaxRequest', $environmentAdapter->get('isAjaxRequest'));

        return $template->getResponse();
    }
}
