(function () {
    'use strict';
    var lockName = 'vela-seo-metadata-invalid';
    var locked = false;
    var lastMessage = '';
    function schemaError(text) {
        if (!text.trim()) return '';
        if (new TextEncoder().encode(text).length > 65536) return 'Schema 最多 64KB。';
        try {
            var data = JSON.parse(text);
            var object = function (value) { return value !== null && typeof value === 'object' && !Array.isArray(value); };
            if (object(data) || (Array.isArray(data) && data.length > 0 && data.every(object))) return '';
        } catch (error) { /* The message is about the input, never the raw exception. */ }
        return 'Schema 须为有效的 JSON 对象或对象数组。';
    }
    function urlError(text) {
        if (!text.trim()) return '';
        try {
            var url = new URL(text.trim());
            if ((url.protocol === 'https:' || url.protocol === 'http:') && url.hostname && !url.username && !url.password) return '';
        } catch (error) { /* Invalid URLs are rejected, not resolved relatively. */ }
        return '网址须为完整的 http:// 或 https:// 地址，且不包含账号密码。';
    }
    function validate() {
        var fields = document.querySelectorAll('.vela-seo-fields [name^="vela_seo_metadata["]');
        if (!fields.length) return '';
        var message = '';
        fields.forEach(function (field) {
            var error = '';
            if (field.name === 'vela_seo_metadata[schema]') error = schemaError(field.value);
            if (field.type === 'url') error = urlError(field.value);
            if (typeof field.setCustomValidity === 'function') field.setCustomValidity(error);
            if (error && !message) message = error;
        });
        var values = {}; fields.forEach(function (field) { values[field.name] = field.value; });
        function get(key) { return values['vela_seo_metadata[' + key + ']'] || ''; }
        function fail(name, error) { fields.forEach(function (field) { if (field.name === name && field.setCustomValidity) field.setCustomValidity(error); }); if (!message) message = error; }
        var price = get('product_price').trim(), currency = get('product_currency');
        if (price && !/^[0-9]{1,12}(?:\.[0-9]{1,6})?$/.test(price)) fail('vela_seo_metadata[product_price]', '产品价格须为非负数字，最多 12 位整数和 6 位小数。');
        if (!get('schema').trim() && get('schema_type') === 'Product' && Boolean(price) !== Boolean(currency)) fail('vela_seo_metadata[product_price]', '产品报价须同时填写价格和货币；询价产品可两项都留空。');
        function productFail(key, error) { fail('vela_seo_metadata[' + key + ']', error); }
        function decimal(value) { return /^[0-9]{1,12}(?:\.[0-9]{1,6})?$/.test(value); }
        function date(value) {
            if (!/^[0-9]{4}-[0-9]{2}-[0-9]{2}$/.test(value) || Number(value.slice(0,4)) < 1) return false;
            var parsed = new Date(value + 'T00:00:00Z');
            return !isNaN(parsed.getTime()) && parsed.toISOString().slice(0,10) === value;
        }
        var gtin = get('product_gtin').trim();
        if (gtin) {
            var validGtin = /^(?:[0-9]{8}|[0-9]{12}|[0-9]{13}|[0-9]{14})$/.test(gtin), sum = 0, weight = 3;
            for (var i = gtin.length - 2; i >= 0; i--) { sum += Number(gtin[i]) * weight; weight = weight === 3 ? 1 : 3; }
            if (!validGtin || (10 - sum % 10) % 10 !== Number(gtin[gtin.length - 1])) productFail('product_gtin','GTIN 须为 8、12、13 或 14 位数字，且校验位正确。');
        }
        ['shipping_country','return_country'].forEach(function (key) {
            var country = get(key).trim().toUpperCase();
            var field = Array.from(fields).find(function (item) { return item.name === 'vela_seo_metadata[' + key + ']'; });
            var allowed = field && field.getAttribute ? field.getAttribute('data-seo-countries') : '';
            if (country && (!/^[A-Z]{2}$/.test(country) || (allowed && allowed.split(' ').indexOf(country) < 0))) productFail(key,'国家须为有效的两位 ISO 代码，例如 CN、US、GB。');
        });
        if (get('product_price_until') && !date(get('product_price_until'))) productFail('product_price_until','报价有效期须为有效日期 YYYY-MM-DD。');
        ['shipping_rate','return_shipping_fee'].forEach(function (key) { if (get(key).trim() && !decimal(get(key).trim())) productFail(key,'运费须为非负数字，最多 12 位整数和 6 位小数。'); });
        ['shipping_handling_min','shipping_handling_max','shipping_transit_min','shipping_transit_max','return_days','rating_count','review_count'].forEach(function (key) { if (get(key).trim() && !/^[0-9]{1,6}$/.test(get(key).trim())) productFail(key,'天数和次数须为最多 6 位的非负整数。'); });
        function rating(value) { return decimal(value) && Number(value) >= 1 && Number(value) <= 5; }
        if (get('rating_value').trim() && !rating(get('rating_value').trim())) productFail('rating_value','评分须在 1 至 5 之间。');
        var activeProduct = !get('schema').trim() && get('schema_type') === 'Product';
        var reviews = {};
        fields.forEach(function (field) { var match = field.name.match(/\[reviews\]\[(\d+)\]\[(author|rating|body|date)\]$/); if (match) { reviews[match[1]] = reviews[match[1]] || {}; reviews[match[1]][match[2]] = field; } });
        var reviewTotal = 0;
        Object.keys(reviews).forEach(function (key) {
            var row = reviews[key];
            function value(name) { return row[name] ? row[name].value.trim() : ''; }
            if (!value('author') && !value('rating') && !value('body') && !value('date')) return;
            reviewTotal++;
            if (value('rating') && !rating(value('rating'))) fail(row.rating.name,'评价评分须在 1 至 5 之间。');
            if (value('date') && !date(value('date'))) fail(row.date.name,'评价日期须为有效日期 YYYY-MM-DD。');
            if (activeProduct && (!value('author') || !value('rating') || !value('body'))) productFail('schema_type','每条评价须同时填写真实作者、评分和页面可见正文。');
        });
        if (activeProduct) {
            var offerKeys = ['product_condition','product_price_until','shipping_country','shipping_rate','shipping_handling_min','shipping_handling_max','shipping_transit_min','shipping_transit_max','return_country','return_category','return_days','return_method','return_fees','return_shipping_fee'];
            offerKeys.forEach(function (key) { if (get(key).trim() && (!price || !currency)) productFail(key,'商品状况、有效期、配送和退货信息需要完整的价格及货币；询价产品请留空。'); });
            if (Boolean(get('shipping_country').trim()) !== Boolean(get('shipping_rate').trim())) productFail('shipping_country','配送国家和运费须同时填写，免运费填写 0。');
            var hasTime = false;
            ['handling','transit'].forEach(function (kind) {
                var min = get('shipping_' + kind + '_min').trim(), max = get('shipping_' + kind + '_max').trim();
                if (Boolean(min) !== Boolean(max) || (min && Number(min) > Number(max))) productFail('shipping_' + kind + '_min','配送时效的最少和最多天数须成对填写，且最少不大于最多。');
                if (min || max) hasTime = true;
            });
            if (hasTime && (!get('shipping_country').trim() || !get('shipping_rate').trim() || !get('shipping_handling_min').trim() || !get('shipping_transit_min').trim())) productFail('shipping_country','配送时效须同时提供完整运费、备货天数和运输天数。');
            var category = get('return_category');
            var returnPresent = ['return_country','return_category','return_days','return_method','return_fees','return_shipping_fee'].some(function (key) { return Boolean(get(key).trim()); });
            if (returnPresent) {
                if (!get('return_country').trim() || !category) productFail('return_category','退货政策须同时指定国家和政策类型。');
                if (category === 'MerchantReturnFiniteReturnWindow' && !get('return_days').trim()) productFail('return_days','限定期限的退货政策须填写退货天数。');
                if (category !== 'MerchantReturnFiniteReturnWindow' && get('return_days').trim()) productFail('return_days','仅限定期限的退货政策可填写退货天数。');
                if (category === 'MerchantReturnNotPermitted' && (get('return_method') || get('return_fees') || get('return_shipping_fee').trim())) productFail('return_category','不接受退货时请清空退货方式和费用。');
                if (get('return_fees') === 'ReturnShippingFees') {
                    if (!get('return_shipping_fee').trim() || Number(get('return_shipping_fee')) <= 0) productFail('return_shipping_fee','商家收取退货运费时须填写大于 0 的金额；免费退货请选择免费。');
                } else if (get('return_shipping_fee').trim()) productFail('return_shipping_fee','仅商家收取退货运费时可填写金额。');
            }
            var hasRating = get('rating_value').trim() || get('rating_count').trim() || get('review_count').trim();
            ['rating_count','review_count'].forEach(function (key) { if (get(key).trim() && Number(get(key)) < 1) productFail(key,'已填写的评分次数和评价次数须大于 0。'); });
            if (hasRating && (!get('rating_value').trim() || (Number(get('rating_count')) < 1 && Number(get('review_count')) < 1))) productFail('rating_value','汇总评分须填写 1 至 5 的评分，及至少一项大于 0 的评分次数或评价次数。');
            if (get('rating_count').trim() && get('review_count').trim() && Number(get('review_count')) > Number(get('rating_count'))) productFail('review_count','评价次数不能大于评分次数。');
            if (reviewTotal > 10) productFail('schema_type','产品评价最多 10 条。');
            if ((get('rating_count').trim() && reviewTotal > Number(get('rating_count'))) || (get('review_count').trim() && reviewTotal > Number(get('review_count')))) productFail('review_count','列出的评价数量不能大于声明的总次数。');
        }
        if (!get('schema').trim() && get('schema_type') === 'FAQPage') {
            var faq = {}; fields.forEach(function (field) { var match = field.name.match(/\[faq\]\[(\d+)\]\[(question|answer)\]$/); if (match) { faq[match[1]] = faq[match[1]] || {}; faq[match[1]][match[2]] = field; } });
            var complete = 0;
            Object.keys(faq).forEach(function (key) { var q = faq[key].question, a = faq[key].answer; var hasQ = q && q.value.trim(), hasA = a && a.value.trim(); if (hasQ && hasA) complete++; else if (hasQ || hasA) fail(((!hasQ ? q : a) || {name:'vela_seo_metadata[schema_type]'}).name, '每组 FAQ 须同时填写问题和回答。'); });
            if (!complete) fail('vela_seo_metadata[schema_type]', 'FAQPage 至少需要一组页面中可见的问题和回答。');
        }
        document.querySelectorAll('.vela-seo-editor-error').forEach(function (notice) {
            notice.textContent = message;
            notice.hidden = !message;
        });
        var dispatch = window.wp && window.wp.data && window.wp.data.dispatch;
        var editor = dispatch ? dispatch('core/editor') : null;
        if (editor && typeof editor.lockPostSaving === 'function') {
            if (message && !locked) { editor.lockPostSaving(lockName); locked = true; }
            if (!message && locked) { editor.unlockPostSaving(lockName); locked = false; }
            var notices = dispatch('core/notices');
            if (message !== lastMessage && notices) {
                if (message) notices.createErrorNotice('SEO 未保存：' + message, { id: lockName, isDismissible: false });
                else notices.removeNotice(lockName);
            }
        }
        lastMessage = message;
        return message;
    }
    function changed(event) {
        if (event.target && event.target.name && event.target.name.indexOf('vela_seo_metadata[') === 0) validate();
    }
    document.addEventListener('input', changed, true);
    document.addEventListener('change', changed, true);
    document.addEventListener('submit', function (event) {
        if (event.target.querySelector && event.target.querySelector('.vela-seo-fields') && validate()) {
            event.preventDefault();
            var field = event.target.querySelector('.vela-seo-fields :invalid');
            if (field) {
                var details = field.closest('details');
                if (details) details.open = true;
                field.focus();
                field.reportValidity();
            }
        }
    }, true);
    if (document.readyState === 'loading') document.addEventListener('DOMContentLoaded', validate);
    else validate();
}());
