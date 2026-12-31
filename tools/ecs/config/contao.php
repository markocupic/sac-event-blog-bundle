<?php

declare(strict_types=1);

/*
 * ECS configuration for the "contao" folder (DCA, config, language files).
 * Same rules as default.php, but the double arrows of an array are aligned.
 */

use Contao\EasyCodingStandard\Set\SetList;
use PhpCsFixer\Fixer\Comment\HeaderCommentFixer;
use PhpCsFixer\Fixer\Operator\BinaryOperatorSpacesFixer;
use Symplify\EasyCodingStandard\Config\ECSConfig;
use Symplify\EasyCodingStandard\ValueObject\Option;

return ECSConfig::configure()
	->withSets([
		SetList::CONTAO,
		\Markocupic\EasyCodingStandard\Set\SetList::MARKOCUPIC,
		])
	->withPaths([
		__DIR__ . '/../../../contao',
	])
	->withSkip([
		'*.docx',
		'*.jpg',
		'*.jpeg',
		'*.png',
		'*.ttf',
		\Contao\EasyCodingStandard\Fixer\CommentLengthFixer::class          => ['*.php'],
		// The aligned double arrows need more than one space
		\SlevomatCodingStandard\Sniffs\Whitespaces\DuplicateSpacesSniff::class => ['*.php'],
		\PhpCsFixer\Fixer\Whitespace\MethodChainingIndentationFixer::class  => [
			'*/DependencyInjection/Configuration.php',
		],
	])
	->withParallel()
	->withSpacing(Option::INDENTATION_SPACES, "\n")
	->withConfiguredRule(HeaderCommentFixer::class, [
		'header' => "This file is part of SAC Event Blog Bundle.\n\n(c) Marko Cupic <m.cupic@gmx.ch>\n@license GPL-3.0-or-later\nFor the full copyright and license information,\nplease view the LICENSE file that was distributed with this source code.\n@link https://github.com/markocupic/sac-event-blog-bundle",
	])
	// Contao style: align the double arrows of an array (DCA, config and language files)
	->withConfiguredRule(BinaryOperatorSpacesFixer::class, [
		'operators' => ['=>' => 'align_single_space_minimal'],
	])
	->withCache(sys_get_temp_dir() . '/ecs/markocupic/sac-event-blog-bundle/contao');
