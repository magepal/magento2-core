<?php
/**
 * Copyright © MagePal LLC. All rights reserved.
 * See COPYING.txt for license details.
 * https://www.magepal.com | support@magepal.com
 */

namespace MagePal\Core\Block\Adminhtml\System\Config\Composer;

use Magento\Backend\Block\Template\Context;
use Magento\Config\Block\System\Config\Form\Field;
use Magento\Framework\Data\Form\Element\AbstractElement;
use Magento\Framework\Escaper;
use MagePal\Core\Model\Module;

class Version extends Field
{
    /**
     * @var Module
     */
    private $module;

    /**
     * @var Escaper
     */
    private $escaper;

    /**
     * @param Context $context
     * @param Module $module
     * @param Escaper $escaper
     * @param array $data
     */
    public function __construct(
        Context $context,
        Module $module,
        Escaper $escaper,
        array $data = []
    ) {
        parent::__construct($context, $data);
        $this->module = $module;
        $this->escaper = $escaper;
    }

    /**
     * @param  AbstractElement $element
     * @return string
     */
    public function render(AbstractElement $element)
    {
        // Remove scope label
        $element->unsScope()->unsCanUseWebsiteValue()->unsCanUseDefaultValue();
        return parent::render($element);
    }

    /**
     * @param  AbstractElement $element
     * @return string
     */
    protected function _getElementHtml(AbstractElement $element)
    {
        $isElementIdModuleName = (strpos((string)$element->getOriginalData('id'), 'MagePal_') === 0);
        $moduleName = $isElementIdModuleName ? $element->getOriginalData('id') : $this->getModuleName();

        return 'v' . $this->escaper->escapeHtml($this->module->getInstalledVersion($moduleName));
    }
}
