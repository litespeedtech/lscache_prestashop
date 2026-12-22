<?php
/**
 * LiteSpeed Cache for Prestashop.
 *
 * NOTICE OF LICENSE
 *
 * This program is free software: you can redistribute it and/or modify
 * it under the terms of the GNU General Public License as published by
 * the Free Software Foundation, either version 3 of the License, or
 * (at your option) any later version.
 *
 * This program is distributed in the hope that it will be useful,
 * but WITHOUT ANY WARRANTY; without even the implied warranty of
 * MERCHANTABILITY or FITNESS FOR A PARTICULAR PURPOSE.  See the
 * GNU General Public License for more details.
 *
 *  You should have received a copy of the GNU General Public License
 *  along with this program.  If not, see https://opensource.org/licenses/GPL-3.0 .
 *
 * @author   LiteSpeed Technologies
 * @copyright  Copyright (c) 2017 LiteSpeed Technologies, Inc. (https://www.litespeedtech.com)
 * @license     https://opensource.org/licenses/GPL-3.0
 */
namespace LiteSpeed\Cache;

use Symfony\Component\EventDispatcher\EventSubscriberInterface;
use Symfony\Component\HttpKernel\KernelEvents;

/**
 * Moving a product inside a category (Catalog > Products, filtered by category) writes the new positions directly to
 * the database and PrestaShop calls no hook, so the cached category page kept the old order. Purge that category once
 * the move has been handled.
 */
class ProductPositionSubscriber implements EventSubscriberInterface
{
    const UPDATE_POSITION_ROUTE = 'admin_products_update_position';

    public static function getSubscribedEvents(): array
    {
        return [KernelEvents::RESPONSE => 'purgeCategory'];
    }

    /**
     * @param \Symfony\Component\HttpKernel\Event\KernelEvent $event not type hinted: ResponseEvent does not exist in Symfony 3
     */
    public function purgeCategory($event)
    {
        $request = $event->getRequest();
        if ($request->attributes->get('_route') !== self::UPDATE_POSITION_ROUTE) {
            return;
        }
        $categoryId = (int) $request->query->get('id_category');
        // getInstanceByName also loads the module file, where LiteSpeedCacheConfig comes from
        if ($categoryId > 0 && \Module::getInstanceByName('litespeedcache')) {
            \Hook::exec('litespeedCachePurge', [
                'from' => 'ProductPositionSubscriber',
                'public' => [\LiteSpeedCacheConfig::TAG_PREFIX_CATEGORY . $categoryId],
            ]);
        }
    }
}
