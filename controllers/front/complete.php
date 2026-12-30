<?php
/**
* NOTICE OF LICENSE
*
*  @author    Kjeld Borch Egevang
*  @copyright 2020 QuickPay
*  @license   http://opensource.org/licenses/afl-3.0.php  Academic Free License (AFL 3.0)
*
*  $Date: 2021/01/05 08:05:42 $
*  E-mail: support@quickpay.net
*/

class QuickPayCompleteModuleFrontController extends ModuleFrontController
{
    public function init()
    {
        $id_cart = (int)Tools::getValue('id_cart');
        $id_module = (int)Tools::getValue('id_module');
        $key = Tools::getValue('key');
        if (!$id_module || !$key) {
            Tools::redirect('history.php');
        }
        for ($i = 0; $i < 10; $i++) {
            /* Wait for validation. The payment is marked as accepted before the order is created,
               so also wait for the order. Otherwise the customer misses the order confirmation. */
            $trans = Db::getInstance()->getRow('SELECT *
                FROM '._DB_PREFIX_.'quickpay_execution
                WHERE `id_cart` = '.(int)$id_cart.'
                ORDER BY `id_cart` ASC', false);
            if ($trans && $trans['accepted'] && Db::getInstance()->getValue('SELECT `id_order`
                FROM '._DB_PREFIX_.'orders
                WHERE `id_cart` = '.(int)$id_cart.' AND `current_state` > 0', false)) {
                break;
            }
            sleep(1);
        }
        if ($trans && !$trans['accepted']) {
            $quickpay = new QuickPay();
            $setup = $quickpay->getSetup();
            $json = $quickpay->doCurl('payments/'.$trans['trans_id']);
            $vars = $quickpay->jsonDecode($json);
            $json = json_encode($vars);
            if ($vars->accepted == 1) {
                $checksum = $quickpay->sign($json, $setup->private_key);
                $header = array('Quickpay-checksum-sha256: '.$checksum);
                $cart = new Cart((int)$id_cart);
                if (Validate::isLoadedObject($cart) && $cart->id_customer) {
                    $customer = new Customer($cart->id_customer);
                    if (Validate::isLoadedObject($customer)) {
                        $this->context->customer = $customer;
                    }
                }
                if (Configuration::get('PS_SHOP_ENABLE')) {
                    $this->doCurl($vars->link->callback_url, $json, $header);
                } else {
                    die('Shop is in maintenance');
                }
            }
        }
        unset($this->context->cookie->id_cart);
        parent::init();
        if (_PS_VERSION_ >= '1.7.7.0') {
            $id_order = Order::getIdByCartId((int)$id_cart);
        } else {
            $id_order = Order::getOrderByCartId((int)$id_cart);
        }
        if (!$id_order) {
            Tools::redirect('history.php');
        }
        $order = new Order((int)$id_order);
        $customer = new Customer($order->id_customer);
        if (!$this->context->cookie->id_customer) {
            $quickpay = new QuickPay();
            $trans = Db::getInstance()->getRow('SELECT *
                FROM '._DB_PREFIX_.'quickpay_execution
                WHERE `id_cart` = '.(int)$id_cart.'
                ORDER BY `id_cart` ASC');
            $json = $trans['json'];
            $vars = $quickpay->jsonDecode($json);
            $query = parse_url($vars->link->continue_url, PHP_URL_QUERY);
            parse_str($query, $args);
            if ($args['key'] == $key) {
                $key = $customer->secure_key;
            }
            $this->context->cookie->id_customer = $customer->id;
        }
        if (!Validate::isLoadedObject($order) ||
                $customer->secure_key != $key) {
            Tools::redirect('history.php');
        }
        Tools::redirect(
            'index.php?controller=order-confirmation&id_cart='.$id_cart.
            '&id_module='.$id_module.
            '&id_order='.$id_order.
            '&key='.$key
        );
    }


    public function doCurl($url, $json, $header)
    {
        $ch = curl_init();
        curl_setopt($ch, CURLOPT_URL, $url);
        curl_setopt($ch, CURLOPT_POSTFIELDS, $json);
        curl_setopt($ch, CURLOPT_HTTPHEADER, $header);
        curl_setopt($ch, CURLOPT_RETURNTRANSFER, true);
        curl_exec($ch);
    }
}
