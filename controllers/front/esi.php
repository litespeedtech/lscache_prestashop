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
 * @copyright  Copyright (c) 2017-2020 LiteSpeed Technologies, Inc. (https://www.litespeedtech.com)
 * @license     https://opensource.org/licenses/GPL-3.0
 */

use LiteSpeedCacheEsiItem as EsiItem;
use LiteSpeedCacheHelper as LSHelper;
use LiteSpeedCacheLog as LSLog;

require_once _PS_MODULE_DIR_ . 'litespeedcache/classes/HookParamsResolver.php';

class LiteSpeedCacheEsiModuleFrontController extends ModuleFrontController
{
    public function __construct()
    {
        $this->content_only = true;
        $this->display_header = false;
        $this->display_header_javascript = false;
        $this->display_footer = false;
        parent::__construct();
    }

    public function display()
    {
        if (_LITESPEED_DEBUG_ >= LSLog::LEVEL_ESI_INCLUDE) {
            LSLog::log('In ESI controller display', LSLog::LEVEL_ESI_INCLUDE);
        }

        $lsc = Module::getInstanceByName(LiteSpeedCache::MODULE_NAME);
        $html = '';

        if (LiteSpeedCache::setVaryCookie()) {
            $html = '<!-- EnvChange - reload -->';
            LSLog::log($html, LSLog::LEVEL_ESI_OUTPUT);
            $related = false;
        } else {
            $item = EsiItem::decodeEsiUrl();

            if (is_string($item)) {
                if (_LITESPEED_DEBUG_ >= LSLog::LEVEL_EXCEPTION) {
                    LSLog::log('Invalid ESI url ' . $item, LSLog::LEVEL_EXCEPTION);
                }
                return;
            }
            $this->populateItemContent($item);
            $html = $item->getContent();

            if ($html == EsiItem::RES_FAILED) {
                if (_LITESPEED_DEBUG_ >= LSLog::LEVEL_EXCEPTION) {
                    LSLog::log('Invalid ESI url - module not found ', LSLog::LEVEL_EXCEPTION);
                }

                return;
            }
            $related = $item->getId();
            $lsc->addCacheControlByEsiModule($item);
        }

        $related = LSHelper::getRelatedItems($related);
        $inline = '';
        foreach ($related as $ri) {
            $this->populateItemContent($ri);
            $inline .= $ri->getInline();
        }

        if ($inline) {
            $lsc->setEsiOn();
        }

        if (_LITESPEED_DEBUG_ >= LSLog::LEVEL_ESI_OUTPUT) {
            LSLog::log('ESI controller output ' . $inline . $html, LSLog::LEVEL_ESI_OUTPUT);
        }
        ob_clean();
        echo $inline . $html;
        ob_end_flush();        
    }

    private function populateItemContent($item)
    {
        switch ($item->getParam('pt')) {
            case EsiItem::ESI_RENDERWIDGET:
                $this->processRenderWidget($item);
                break;
            case EsiItem::ESI_CALLHOOK:
                $this->processCallHook($item);
                break;
            case EsiItem::ESI_SMARTYFIELD:
                $this->processSmartyField($item);
                break;
            case EsiItem::ESI_JSDEF:
                LscIntegration::processJsDef($item);
                break;
            case EsiItem::ESI_TOKEN:
                $this->processToken($item);
                break;
            case EsiItem::ESI_ENV:
                $this->processEnv($item);
                break;
            default:
                $item->setFailed();
        }
        if (_LITESPEED_DEBUG_ >= LSLog::LEVEL_ESI_INCLUDE) {
            LSLog::log(__FUNCTION__ . ' ' . $item->getInfoLog(), LSLog::LEVEL_ESI_INCLUDE);
        }
    }

    private function initWidget($moduleName, &$params)
    {
        $module = Module::getInstanceByName($moduleName);
        if ($module != null) {
            $params['smarty'] = $this->context->smarty;
            $params['cookie'] = $this->context->cookie;
            $params['cart'] = $this->context->cart;

            $smarty = $params['smarty'];
            $urls = $smarty->getTemplateVars('urls');
            if (is_array($urls) && isset($urls['current_url'], $urls['base_url'])
                && strpos($urls['current_url'], 'litespeedcache/esi') !== false) {
                // ESI is an internal fragment, never a post-login destination.
                $urls['current_url'] = $urls['base_url'];
                $smarty->assign('urls', $urls);
            }           
        }

        return $module;
    }

    private function processRenderWidget($item)
    {
        $params = [];
        if (($module = $this->initWidget($item->getParam('m'), $params)) == null) {
            $item->setFailed();
        } else {
            // Fix: restore original page URI so {$urls.current_url} is correct
            $originalUri = $item->getParam('ouri');
            if ($originalUri) {
                $protocol = (Configuration::get('PS_SSL_ENABLED') ? 'https://' : 'http://');
                $host = isset($_SERVER['HTTP_HOST']) ? $_SERVER['HTTP_HOST'] : Tools::getHttpHost(true);
                $currentUrl = $protocol . $host . $originalUri;

                $urls = $this->context->smarty->getTemplateVars('urls');
                if ($urls) {
                    $urls['current_url'] = $currentUrl;
                    $this->context->smarty->assign('urls', $urls);
                }
            }

            // h can be empty
            $item->preRenderWidget();
            $item->setContent($module->renderWidget($item->getParam('h'), $params));
        }
    }

    private function processWidgetBlock($item)
    {
        // Revalidate saved/related items too. Never render a request-supplied
        // resource or inject request parameters into the Smarty context.
        $param = $item->getParam();
        $tpl = $item->getParam('t');

        if ( !is_string($tpl) || !$item->getConf()->canInject($param)) {
            $item->setFailed('remote widget template not allowed');
            return;
        }

        // SECURITY PATCH (Sickboards 2026-10-23): only allow real .tpl template files,
        // never Smarty resources like string:/eval:/file: (template injection -> RCE)
        if (!preg_match('#^module:[A-Za-z0-9_\-/.]+\.tpl$#', $tpl) || strpos($tpl, '..') !== false) {
            $item->setFailed('invalid template');

            return;
        } 

        $params = [];
        if (($module = $this->initWidget($item->getParam('m'), $params)) == null) {
            $item->setFailed();
        } else {

            $this->handleModuleVariables($params, $item);

            $this->context->smarty->assign($module->getWidgetVariables('', $params));

            $item->setContent($this->context->smarty->fetch($tpl));
        }
    }

    private function processCallHook($item)
    {
        $param = $item->getParam();
        $method = $item->getParam('mt');

        // SECURITY PATCH (Sickboards 2026-10-23): only call hook methods allowed in the ESI config
        if ( !is_string($method) || !preg_match('/^(hook[A-Za-z0-9_]+|renderWidget)$/i', $method)
            || !$item->getConf()->canInject($param)) {
            $item->setFailed('invalid method');
            return;
        }

        $params = [];
        if ((($module = $this->initWidget($item->getParam('m'), $params)) == null)  || !method_exists($module, $method)) {

            $item->setFailed();
        } else {
            $this->handleModuleVariables($params, $item);

            if (method_exists($module, 'getWidgetVariables')) {
                $this->context->smarty->assign($module->getWidgetVariables('', $params));
            }

            $content = $module->$method($params);

            // Avoid empty ESI fragments: some hooks/modules may return NULL or empty content
            if ($content === null || $content === ''){
                $content = '&nbsp;';
            }

            $item->setContent($content);
        }
    }

    private function handleModuleVariables(&$params, $item){
        $smarty = $params['smarty'];

        if(($mp=$item->getParam('mp')) && ($tas = $item->getConf()->getTemplateArgs())){
            $tas1 = explode(',', $tas);
            $mp1 = json_decode($mp, true);
            $i=0;
            foreach($tas1 as $mv){
                $mvs = explode('.', trim($mv));
                if($mvs[0]!='smarty'){
                    if(!$mvs[1]){
                        $params[$mvs[0]] = $mp1[$i];                        
                    } else {
                        if(isset($params[$mvs[0]])){

                            $params[$mvs[0]][$mvs[1]] = $mp1[$i];
                        } else {
                            $params[$mvs[0]] = [$mvs[1]=>$mp1[$i]];
                        }
                    }
                } else if(!$mvs[2]){
                    $smarty->assign($mvs[1],$mp1[$i]);
                } else {
                    $mv2 = $smarty->getTemplateVars($mvs[1]);
                    if($mv2){
                        $mv2[$mvs[2]] = $mp1[$i];
                        $smarty->assign($mvs[1],$mv2);
                    } else {
                        $mp2 = [$mvs[2]=>$mp1[$i]];
                        $smarty->assign($mvs[1],$mp2);
                    }
                }
                $i++;
            }
        }

        // Apply hook-specific parameter fixes for ESI rendering
        $hookParamsResolver = new HookParamsResolver($this->context);
        $hookParamsResolver->resolve($item, $params);
    }

    private function processToken($item)
    {
        $item->setContent(Tools::getToken(false));
    }

    private function processEnv($item)
    {
        $item->setContent('');
    }

    private function processSmartyField($item)
    {
        $f = $item->getParam('f');
        if ($f == 'widget') {
            $this->processRenderWidget($item);
        } elseif ($f == 'widget_block') {
            $this->processWidgetBlock($item);
        } else {
            LscIntegration::processModField($item);
        }
    }
}
