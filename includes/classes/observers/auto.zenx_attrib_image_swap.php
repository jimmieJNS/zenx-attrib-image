<?php
if (!defined('IS_ADMIN_FLAG') && PHP_SAPI !== 'cli') { die('Illegal Access'); }
/**
 * zenX attribute image swap.
 *
 * Uses the core products_options_images_style values:
 *  - Style 6: swap the main gallery image to the chosen attribute image
 *    and show attribute images below the options.
 *  - Style 7: do not show attribute images.
 *  - Style 8: swap the main gallery image only, with no attribute image
 *    shown beside or below the option.
 *
 * This observer only annotates the attribute fields:
 *  - radio/checkbox fields carry data-zenx-attrib-image
 *  - select fields carry a JSON value-id => image map in
 *    data-zenx-attrib-images
 * The actual swap is done client-side by jscript_zenx_attrib_swap.js
 * against the zenX Bootstrap 5 gallery (no ajax round-trip).
 *
 * It also swaps the shopping-cart thumbnail to the chosen attribute
 * image, and reports products with attributes to the template even
 * when those attributes are unpriced (e.g. colour choices), so they
 * render instead of being hidden by the priced-attributes gate.
 *
 * Delete this file (+ the jscript) to revert.
 */
class zcObserverZenxAttribImageSwap extends base
{
    private array $imageMap = [];   // options_values_id => image path, current option
    private int $currentStyle = 0;
    private int $currentType = 0;

    public function __construct()
    {
        $this->attach($this, [
            'NOTIFY_ATTRIBUTES_MODULE_START_OPTION',
            'NOTIFY_ATTRIBUTES_MODULE_START_OPTIONS_LOOP',
            'NOTIFY_ATTRIBUTES_MODULE_OPTION_BUILT',
            'NOTIFY_HEADER_SHOPPING_CART_AFTER_PRODUCTS_LOOP',
            'NOTIFY_ZEN_HAS_PRODUCT_ATTRIBUTES_VALUES',
        ]);
    }

    public function update(&$class, $eventID, $param1, &$param2 = null, &$param3 = null, &$param4 = null, &$param5 = null, &$param6 = null, &$param7 = null, &$param8 = null): void
    {
        switch ($eventID) {
            case 'NOTIFY_ZEN_HAS_PRODUCT_ATTRIBUTES_VALUES':
                // param1 = product_id, param2 = &$value_to_return.
                // The zenX product template gates attribute rendering on
                // zen_has_product_attributes_values() (priced attributes
                // only), which hides unpriced attributes (e.g. colours)
                // entirely. Report true for any product with attributes
                // so they render (and can swap images).
                if (function_exists('zen_has_product_attributes') && zen_has_product_attributes((int)$param1)) {
                    $param2 = true;
                }
                break;

            case 'NOTIFY_ATTRIBUTES_MODULE_START_OPTION':
                // param1 = $next_option_name
                $this->imageMap = [];
                $this->currentStyle = (int)($param1['products_options_images_style'] ?? 0);
                $this->currentType = (int)($param1['products_options_type'] ?? 0);
                break;

            case 'NOTIFY_ATTRIBUTES_MODULE_START_OPTIONS_LOOP':
                // param1 = index, param2 = $next_option, param3 = $next_option_name,
                // param4 = &$data_properties
                if (!in_array($this->currentStyle, [6, 8], true)) {
                    break;
                }
                $valueId = (int)($param2['products_options_values_id'] ?? 0);
                $image = trim((string)($param2['attributes_image'] ?? ''));
                if ($valueId > 0 && $image !== '') {
                    $this->imageMap[$valueId] = DIR_WS_IMAGES . $image;
                    // Radio/checkbox fields carry their own data attribute;
                    // for SELECT the map is injected at OPTION_BUILT below.
                    $param4 .= ' data-zenx-attrib-image="' . htmlspecialchars(DIR_WS_IMAGES . $image, ENT_QUOTES, 'UTF-8') . '"'
                        . ' data-zenx-attrib-style="' . $this->currentStyle . '"';
                }
                break;

            case 'NOTIFY_ATTRIBUTES_MODULE_OPTION_BUILT':
                // param1 = $next_option_name, param2 = &$options_name,
                // param3 = &$options_menu, param4 = &$options_comment,
                // param5 = &$options_comment_position, param6 = &$options_html_id,
                // param7 = &$options_attributes_image
                if (in_array($this->currentStyle, [7, 8], true) && is_array($param7) && $param7) {
                    // 7: never show attribute images. 8: swap only, none adjacent/below.
                    $param7[array_key_last($param7)] = '';
                }
                if (in_array($this->currentStyle, [6, 8], true)
                    && $this->currentType === (defined('PRODUCTS_OPTIONS_TYPE_SELECT') ? (int)PRODUCTS_OPTIONS_TYPE_SELECT : 0)
                    && $this->imageMap && is_array($param3) && $param3) {
                    $key = array_key_last($param3);
                    $json = htmlspecialchars(json_encode($this->imageMap), ENT_QUOTES, 'UTF-8');
                    $param3[$key] = preg_replace(
                        '/<select\b/i',
                        '<select data-zenx-attrib-images="' . $json . '" data-zenx-attrib-style="' . $this->currentStyle . '"',
                        $param3[$key],
                        1
                    );
                }
                $this->imageMap = [];
                break;

            case 'NOTIFY_HEADER_SHOPPING_CART_AFTER_PRODUCTS_LOOP':
                // param1 = $productArray (by value in notify; use global)
                global $productArray;
                if (empty($productArray) || !is_array($productArray)) {
                    break;
                }
                foreach ($productArray as $i => $product) {
                    if (empty($product['attributes']) || !is_array($product['attributes'])) {
                        continue;
                    }
                    $image = $this->cartAttributeImage((int)$product['id'], $product['attributes']);
                    if ($image !== '' && defined('IMAGE_SHOPPING_CART_STATUS') && IMAGE_SHOPPING_CART_STATUS == 1) {
                        $productArray[$i]['productsImage'] = zen_image(
                            DIR_WS_IMAGES . $image,
                            $product['productsName'],
                            (int)IMAGE_SHOPPING_CART_WIDTH,
                            (int)IMAGE_SHOPPING_CART_HEIGHT
                        );
                    }
                }
                break;
        }
    }

    /** Last chosen style-6/8 attribute image for a cart line, or ''. */
    private function cartAttributeImage(int $productsId, array $attributes): string
    {
        global $db;
        $found = '';
        foreach ($attributes as $optionId => $value) {
            $valueId = (int)($value['options_values_id'] ?? 0);
            if ($valueId <= 0) {
                continue;
            }
            $r = $db->Execute(
                "SELECT pa.attributes_image FROM " . TABLE_PRODUCTS_ATTRIBUTES . " pa
                   JOIN " . TABLE_PRODUCTS_OPTIONS . " po ON po.products_options_id = pa.options_id
                  WHERE pa.products_id = " . $productsId . "
                    AND pa.options_values_id = " . $valueId . "
                    AND po.products_options_images_style IN (6, 8)
                    AND pa.attributes_image <> '' LIMIT 1"
            );
            if (!$r->EOF && trim((string)$r->fields['attributes_image']) !== '') {
                $found = trim((string)$r->fields['attributes_image']);
            }
        }
        return $found;
    }
}
