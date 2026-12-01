import test from 'node:test';
import assert from 'node:assert/strict';
import { classify } from '../../ops/audit/ad-request-classifier.mjs';

test('ad, bid, impression and viewability requests never leave the trace browser', () => {
    for (const url of [
        'https://securepubads.g.doubleclick.net/gampad/ads?iu=/123/home',
        'https://pubads.g.doubleclick.net/gampad/ads?output=xml_vast4',
        'https://googleads.g.doubleclick.net/pagead/ads?client=ca-pub-1',
        'https://securepubads.g.doubleclick.net/pcs/view?xai=1',
        'https://pagead2.googlesyndication.com/pagead/adview?ai=1',
        'https://tpc.googlesyndication.com/simgad/123',
        'https://ib.adnxs.com/ut/v3/prebid',
        'https://hbopenbid.pubmatic.com/translator?source=prebid-client',
        'https://bidder.criteo.com/cdb',
        'https://a.publisher-ssp.example/openrtb2/auction',
        'https://cdn.taboola.com/libtrc/x/loader.js',
    ]) assert.equal(classify(url), 'block', url);
});

test('the page, Horus Loader, Traffic Gate, Turnstile and ad libraries still load', () => {
    for (const url of [
        'https://natega.bluekl.com/',
        'https://cdn.horusmedia.net/assets/hm-loader.min.js',
        'https://cdn.horusmedia.net/assets/prebid/horus-prebid.js',
        'https://verify.horusmedia.net/traffic-gate/?protocol=2',
        'https://siteverify.horusmedia.net/verify',
        'https://challenges.cloudflare.com/turnstile/v0/api.js',
        'https://securepubads.g.doubleclick.net/tag/js/gpt.js',
        'https://securepubads.g.doubleclick.net/pagead/managed/js/gpt/m202611200101/pubads_impl.js',
        'https://pagead2.googlesyndication.com/pagead/js/adsbygoogle.js',
        'https://fonts.googleapis.com/css2?family=Inter',
    ]) assert.equal(classify(url), 'allow', url);
});
