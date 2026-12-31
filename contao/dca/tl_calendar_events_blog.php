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

use Contao\DataContainer;
use Contao\DC_Table;
use Contao\Input;
use Contao\System;
use Markocupic\SacEventBlogBundle\Config\PublishState;
use Markocupic\SacEventBlogBundle\Controller\ContentElement\MemberDashboardEventBlogWriteController;

$GLOBALS['TL_DCA']['tl_calendar_events_blog'] = [
    'config' => [
        'dataContainer'    => DC_Table::class,
        'enableVersioning' => true,
        'notCopyable'      => true,
        'closed'           => true,
        'sql'              => [
            'keys' => [
                'id'          => 'primary',
                'eventId'     => 'index',
                'sacMemberId' => 'index',
            ],
        ],
    ],
    'list' => [
        'sorting' => [
            'mode'        => DataContainer::MODE_SORTABLE,
            'fields'      => ['eventStartDate DESC'],
            'panelLayout' => 'filter;sort,search,limit',
        ],
        'label' => [
            'fields' => [
                'publishState',
                'checkedByInstructor',
                'title',
                'authorName',
            ],
            'showColumns' => true,
        ],
        'global_operations' => [
            'all',
        ],
        'operations' => [
            'edit',
            'delete',
            'show',
            'exportBlog' => [
                'label' => &$GLOBALS['TL_LANG']['tl_calendar_events_blog']['exportBlog'],
                'href'  => 'action=exportBlog',
                'icon'  => 'bundles/markocupicsaceventblog/icons/file-word-regular.svg',
            ],
        ],
    ],
    'palettes' => [
        'default' => '
		{publishState_legend},publishState,checkedByInstructor;
		{author_legend},dateAdded,sacMemberId,authorName;
		{event_legend},eventId,title,eventTitle,eventSubstitutionText,organizers,tourWaypoints,tourProfile,tourTechDifficulty,text,tourHighlights,tourPublicTransportInfo,youTubeId,multiSRC',
    ],
    'fields' => [
        'id' => [
            'sql' => 'int(10) unsigned NOT NULL auto_increment',
        ],
        'eventId' => [
            'label'      => &$GLOBALS['TL_LANG']['tl_calendar_events_blog']['eventId'],
            'foreignKey' => 'tl_calendar_events.title',
            'eval'       => ['readonly' => true],
            'relation'   => ['type' => 'belongsTo', 'load' => 'eager'],
            'sql'        => "int(10) unsigned NOT NULL default '0'",
        ],
        'tstamp' => [
            'sql' => "int(10) unsigned NOT NULL default '0'",
        ],
        'publishState' => [
            'exclude'   => true,
            'filter'    => true,
            'inputType' => 'select',
            'options'   => [PublishState::STILL_IN_PROGRESS, PublishState::APPROVED_FOR_REVIEW, PublishState::PUBLISHED],
            'reference' => &$GLOBALS['TL_LANG']['tl_calendar_events_blog']['publishStateRef'],
            'default'   => 1,
            'eval'      => ['submitOnChange' => true, 'tl_class' => 'clr'],
            'sort'      => true,
            'sql'       => "char(1) NOT NULL default '1'",
        ],
        'checkedByInstructor' => [
            'exclude'   => true,
            'filter'    => true,
            'inputType' => 'checkbox',
            'default'   => 1,
            'eval'      => ['submitOnChange' => false, 'tl_class' => 'clr'],
            'sort'      => true,
            'sql'       => "char(1) NOT NULL default ''",
        ],
        'authorName' => [
            'exclude'   => true,
            'search'    => true,
            'sorting'   => true,
            'filter'    => true,
            'inputType' => 'text',
            'eval'      => ['doNotCopy' => true, 'mandatory' => true, 'maxlength' => 255, 'readonly' => true, 'tl_class' => 'w50'],
            'sql'       => "varchar(255) NOT NULL default ''",
        ],
        'eventTitle' => [
            'exclude'   => true,
            'search'    => true,
            'sorting'   => true,
            'filter'    => true,
            'inputType' => 'text',
            'eval'      => ['doNotCopy' => true, 'mandatory' => true, 'maxlength' => 255, 'readonly' => true, 'tl_class' => 'clr'],
            'sql'       => "varchar(255) NOT NULL default ''",
        ],
        'eventSubstitutionText' => [
            'exclude'   => true,
            'search'    => true,
            'sorting'   => true,
            'filter'    => true,
            'inputType' => 'textarea',
            // maxlength frontend: 128, backend: + 6
            'eval' => ['doNotCopy' => true, 'mandatory' => false, 'readonly' => true, 'rgxp' => 'maxlengthDecoded'.ceil(1.05 * MemberDashboardEventBlogWriteController::getFormFieldConfig('eventSubstitutionText')['maxlength']), 'tl_class' => 'clr'],
            'sql'  => 'text NULL',
        ],
        'eventStartDate' => [
            'sorting' => true,
            'flag'    => DataContainer::SORT_DAY_DESC,
            'sql'     => "int(10) unsigned NOT NULL default '0'",
        ],
        'eventEndDate' => [
            'sql' => "int(10) unsigned NOT NULL default '0'",
        ],
        'eventDates' => [
            'sql' => 'blob NULL',
        ],
        'title' => [
            'exclude'   => true,
            'search'    => true,
            'inputType' => 'text',
            'eval'      => ['doNotCopy' => true, 'mandatory' => true, 'maxlength' => 255, 'tl_class' => 'clr'],
            'sql'       => "varchar(255) NOT NULL default ''",
        ],
        'text' => [
            'exclude'   => true,
            'search'    => true,
            'inputType' => 'textarea',
            // maxlength frontend: 1700, backend: + 5%
            'eval' => ['doNotCopy' => true, 'mandatory' => true, 'rgxp' => 'maxlengthDecoded'.ceil(1.05 * MemberDashboardEventBlogWriteController::getFormFieldConfig('text')['maxlength']), 'tl_class' => 'clr'],
            'sql'  => 'mediumtext NULL',
        ],
        'youTubeId' => [
            'exclude'   => true,
            'search'    => true,
            'filter'    => true,
            'inputType' => 'text',
            'eval'      => ['doNotCopy' => true, 'mandatory' => false, 'maxlength' => 11, 'tl_class' => 'clr'],
            'sort'      => true,
            'sql'       => "varchar(11) NOT NULL default ''",
        ],
        'sacMemberId' => [
            'exclude'   => true,
            'search'    => true,
            'filter'    => true,
            'inputType' => 'text',
            'eval'      => ['doNotCopy' => true, 'doNotShow' => true, 'mandatory' => true, 'maxlength' => 10, 'readonly' => true, 'rgxp' => 'natural', 'tl_class' => 'w50'],
            'sort'      => true,
            'sql'       => 'int(10) unsigned NOT NULL default 0',
        ],
        'multiSRC' => [
            'exclude'   => true,
            'inputType' => 'fileTree',
            'eval'      => [
                'doNotCopy'  => true,
                'extensions' => 'jpg,jpeg',
                'fieldType'  => 'checkbox',
                'files'      => true,
                'isGallery'  => true,
                'mandatory'  => false,
                'multiple'   => true,
                'path'       => System::getContainer()->getParameter('sac_event_blog.asset_dir').'/'.Input::get('id'),
                'tl_class'   => 'clr',
            ],
            'sql' => 'blob NULL',
        ],
        'organizers' => [
            'exclude'    => true,
            'search'     => true,
            'sorting'    => true,
            'filter'     => true,
            'inputType'  => 'select',
            'foreignKey' => 'tl_event_organizer.title',
            'eval'       => ['chosen' => true, 'includeBlankOption' => false, 'mandatory' => true, 'multiple' => true, 'tl_class' => 'clr m12'],
            'relation'   => ['type' => 'hasMany', 'load' => 'lazy'],
            'sql'        => 'blob NULL',
        ],
        'securityToken' => [
            'sql' => "varchar(255) NOT NULL default ''",
        ],
        'dateAdded' => [
            'exclude'   => true,
            'sorting'   => true,
            'flag'      => DataContainer::SORT_MONTH_DESC,
            'inputType' => 'text',
            'default'   => time(),
            'eval'      => ['datepicker' => true, 'doNotCopy' => false, 'mandatory' => true, 'rgxp' => 'date', 'tl_class' => 'w50 wizard'],
            'sql'       => 'int(10) unsigned NOT NULL default 0',
        ],
        'tourWaypoints' => [
            'exclude'   => true,
            'search'    => true,
            'filter'    => true,
            'inputType' => 'textarea',
            // maxlength frontend: 300, backend: + 5%
            'eval' => ['doNotCopy' => true, 'mandatory' => false, 'rgxp' => 'maxlengthDecoded'.ceil(1.05 * MemberDashboardEventBlogWriteController::getFormFieldConfig('tourWaypoints')['maxlength']), 'tl_class' => 'clr'],
            'sort' => true,
            'sql'  => 'mediumtext NULL',
        ],
        'tourProfile' => [
            'exclude'   => true,
            'search'    => true,
            'filter'    => true,
            'inputType' => 'textarea',
            'eval'      => ['doNotCopy' => true, 'mandatory' => false, 'tl_class' => 'clr'],
            'sort'      => true,
            'sql'       => 'mediumtext NULL',
        ],
        'tourTechDifficulty' => [
            'exclude'   => true,
            'search'    => true,
            'filter'    => true,
            'inputType' => 'textarea',
            'eval'      => ['doNotCopy' => true, 'mandatory' => false, 'tl_class' => 'clr'],
            'sort'      => true,
            'sql'       => 'mediumtext NULL',
        ],
        'tourHighlights' => [
            'exclude'   => true,
            'search'    => true,
            'filter'    => true,
            'inputType' => 'textarea',
            'eval'      => ['doNotCopy' => true, 'mandatory' => false, 'tl_class' => 'clr'],
            'sort'      => true,
            'sql'       => 'mediumtext NULL',
        ],
        'tourPublicTransportInfo' => [
            'exclude'   => true,
            'search'    => true,
            'filter'    => true,
            'inputType' => 'textarea',
            'eval'      => ['doNotCopy' => true, 'mandatory' => false, 'tl_class' => 'clr'],
            'sort'      => true,
            'sql'       => 'mediumtext NULL',
        ],
    ],
];
