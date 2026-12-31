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

use Markocupic\SacEventBlogBundle\Config\PublishState;
use Markocupic\SacEventBlogBundle\Controller\ContentElement\MemberDashboardEventBlogWriteController;

// Operations
$GLOBALS['TL_LANG']['tl_calendar_events_blog']['exportBlog'] = ['Blog exportieren', 'Blog mit ID %s exportieren'];

// Legends
$GLOBALS['TL_LANG']['tl_calendar_events_blog']['publishState_legend'] = 'Status Einstellungen';
$GLOBALS['TL_LANG']['tl_calendar_events_blog']['author_legend'] = 'Autor';
$GLOBALS['TL_LANG']['tl_calendar_events_blog']['event_legend'] = 'Event Einstellungen';
$GLOBALS['TL_LANG']['tl_calendar_events_blog']['tourInfoBox_legend'] = "Zusatzfelder 'Veröffentlichen in Mitgliederzeitschrift'";

// References
$GLOBALS['TL_LANG']['tl_calendar_events_blog']['publishStateRef'][PublishState::STILL_IN_PROGRESS] = 'Vom Autor noch in Bearbeitung';
$GLOBALS['TL_LANG']['tl_calendar_events_blog']['publishStateRef'][PublishState::APPROVED_FOR_REVIEW] = 'Vom Autor zur Überprüfung freigegeben';
$GLOBALS['TL_LANG']['tl_calendar_events_blog']['publishStateRef'][PublishState::PUBLISHED] = 'Bericht veröffentlicht und kann vom Autor nicht mehr bearbeitet werden.';

// Fields
$GLOBALS['TL_LANG']['tl_calendar_events_blog']['dateAdded'] = ['Erstellungsdatum', 'Geben Sie das Erstellungsdatum en.'];
$GLOBALS['TL_LANG']['tl_calendar_events_blog']['publishState'] = ['Veröffentlichungs-Level', 'Geben Sie den Veröffenlichungslevel ein.'];
$GLOBALS['TL_LANG']['tl_calendar_events_blog']['checkedByInstructor'] = ['Durch Tourenleiter geprüft', 'Geben Sie an, ob der Bericht durch den verantwortlichen Tourenleiter geprüft wurde.'];
$GLOBALS['TL_LANG']['tl_calendar_events_blog']['sacMemberId'] = ['SAC-Mitgliedernummer des Autors', ''];
$GLOBALS['TL_LANG']['tl_calendar_events_blog']['authorName'] = ['Name des Autors', 'Geben Sie den Namen des Autors an.'];
$GLOBALS['TL_LANG']['tl_calendar_events_blog']['pid'] = ['Event-ID', 'Geben Sie die Event-ID an.'];
$GLOBALS['TL_LANG']['tl_calendar_events_blog']['title'] = ['Titel', 'Geben Sie den Titel für den Bericht ein'];
$GLOBALS['TL_LANG']['tl_calendar_events_blog']['eventTitle'] = ['Event Name', 'Geben Sie den Namen des Events ein, dem der Bericht zugeordnet werden soll.'];
$GLOBALS['TL_LANG']['tl_calendar_events_blog']['text'] = ['Bericht ['.ceil(1.05 * MemberDashboardEventBlogWriteController::getFormFieldConfig('text')['maxlength']).' Zeichen]', 'Geben Sie hier bitte den Bericht ein.'];
$GLOBALS['TL_LANG']['tl_calendar_events_blog']['youTubeId'] = ['Youtube Movie ID', 'Geben Sie bitte die Youtube Movie ID ein.'];
$GLOBALS['TL_LANG']['tl_calendar_events_blog']['multiSRC'] = ['Bilder auswählen', 'Wählen Sie hier die Bilder aus.'];
$GLOBALS['TL_LANG']['tl_calendar_events_blog']['organizers'] = ['Veranstalter/Ortsgruppe', 'Wählen Sie hier den Veranstalter des Events aus.'];
$GLOBALS['TL_LANG']['tl_calendar_events_blog']['eventSubstitutionText'] = ['Ausweichtour ['.ceil(1.05 * MemberDashboardEventBlogWriteController::getFormFieldConfig('eventSubstitutionText')['maxlength']).' Zeichen]', 'Geben Sie eine allfällige Ausweichtour an.'];
$GLOBALS['TL_LANG']['tl_calendar_events_blog']['eventStartDate'] = ['Event-Datum', ''];
$GLOBALS['TL_LANG']['tl_calendar_events_blog']['tourWaypoints'] = ['Tourenstationen mit Höhenangaben ['.ceil(1.05 * MemberDashboardEventBlogWriteController::getFormFieldConfig('tourWaypoints')['maxlength']).' Zeichen]', ''];
$GLOBALS['TL_LANG']['tl_calendar_events_blog']['tourProfile'] = ['Höhenunterschied und Zeitbedarf pro Tag', ''];
$GLOBALS['TL_LANG']['tl_calendar_events_blog']['tourTechDifficulty'] = ['Technische Schwierigkeiten', ''];
$GLOBALS['TL_LANG']['tl_calendar_events_blog']['tourHighlights'] = ['Highlights und Bemerkungen', ''];
$GLOBALS['TL_LANG']['tl_calendar_events_blog']['tourPublicTransportInfo'] = ['Mögliche ÖV-Verbindungen', ''];
