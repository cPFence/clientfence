<?php

declare(strict_types=1);

/**
 * ClientFence: a store link to a product's order page (/order/<slug>?period=1Y&promo=CODE, as WHMCS's
 * billingcycle and promocode links) preselects the billing cycle and applies the promo code through
 * the page's own promo box (checkout.js, or cart.js on the cart page for domain products, configured first).
 * A hosting plan is ordered on the checkout with its domain section (CF-146). A link also preselects the
 * quantity, configurable options and add-ons (CF-700).
 */

use ClientFence\Twig\RequestDataView;
use Twig\Environment;
use Twig\Extra\Intl\IntlExtension;
use Twig\Loader\ArrayLoader;
use Twig\Loader\ChainLoader;
use Twig\Loader\FilesystemLoader;
use Twig\TwigFilter;
use Twig\TwigFunction;

final class PalisadeOrderLinkGuestStub
{
    /** @param array<string, mixed> $values */
    public function __construct(private array $values = [])
    {
    }

    public function __call(string $name, array $args): mixed
    {
        return $this->values[$name] ?? false;
    }
}

/**
 * @param array<string, mixed> $query  the link's query string
 * @param string               $type   the product type: a domain product has its own order form, configured on the page and paid on the cart page
 * @param array<string, mixed> $config the product's public config
 * @param array<string, mixed>|null $client the signed-in client's API answers (null: a guest)
 * @param list<array<string, mixed>> $methods the cart's available payment methods
 * @param list<array<string, mixed>> $addons  the product's add-ons
 * @param list<array<string, mixed>> $options the product's configurable options
 * @param array<string, mixed> $guest other guest API answers
 * @param array<string, mixed>|null $pricing the product's prices (null: free, monthly and yearly)
 */
function renderPalisadeOrderLink(string $template, array $query, string $type = 'custom', array $config = [], ?array $cart = null, ?array $client = null, bool $quantity = false, array $methods = [], array $addons = [], array $options = [], array $guest = [], ?array $pricing = null): string
{
    $loader = new ChainLoader([
        new ArrayLoader([
            'layout_blank.html.twig' => '{% block content %}{% endblock %}',
            'macro_functions.html.twig' => '{% macro recaptcha() %}{% endmacro %}',
            'mod_servicedomain_order_form.html.twig' => '{{ product_details }}',
        ]),
        new FilesystemLoader(PATH_THEMES . '/palisade/html'),
        new FilesystemLoader([PATH_MODS . '/Servicehosting/templates/client', PATH_MODS . '/Servicedomain/templates/client', PATH_MODS . '/Order/templates/client', PATH_MODS . '/Product/templates/client']),
    ]);
    $twig = new Environment($loader, ['strict_variables' => true, 'autoescape' => 'html']);
    $twig->addExtension(new IntlExtension());
    $twig->addGlobal('csp_nonce', 'test-nonce');
    $twig->addFilter(new TwigFilter('trans', static fn (string $text, array $values = []): string => strtr($text, $values)));
    $twig->addFilter(new TwigFilter('trans_plural', static fn (string $text): string => $text));
    $twig->addFilter(new TwigFilter('url', static fn (string $path, ?array $query = null): string => '/' . ltrim($path, '/') . ($query ? '?' . http_build_query($query) : '')));
    $twig->addFilter(new TwigFilter('api_url', static fn (string $path, ?array $query = null, string $role = 'client'): string => "/api/{$role}/{$path}"));
    $twig->addFilter(new TwigFilter('markdown_to_html', static fn (string $text): string => $text));
    $twig->addFunction(new TwigFunction('render_widgets', static fn (string $at, array $context = []): string => (string) ($context['google_return'] ?? '')));
    $twig->addFunction(new TwigFunction('fb_api_form', static fn (array $options): string => 'data-redirect="' . htmlspecialchars((string) ($options['redirect'] ?? '')) . '"', ['is_safe' => ['html']]));
    $twig->addFunction(new TwigFunction('service_type', static fn (?string $type): array => []));

    return $twig->render($template, [
        'request' => new RequestDataView(['ajax' => true] + $query),
        'client' => $client === null ? null : new PalisadeOrderLinkGuestStub($client),
        'settings' => [],
        'product' => [
            'id' => 7, 'type' => $type, 'title' => 'Trial', 'slug' => 'trial', 'description' => '', 'form_id' => 0,
            'allow_quantity_select' => $quantity, 'addons' => $addons, 'config' => $config,
            'pricing' => $pricing ?? ['type' => 'recurrent', 'recurrent' => ['1M' => ['enabled' => true, 'price' => 0, 'setup' => 0], '1Y' => ['enabled' => true, 'price' => 0, 'setup' => 0]]],
        ],
        'guest' => new PalisadeOrderLinkGuestStub($guest + [
            'clientfence_store_open' => true,
            'clientfence_store_info' => ['signup' => true],
            'clientfence_signup_info' => ['open' => true],
            'system_template_exists' => $type !== 'custom',
            'serviceDomain_tlds' => [['tld' => '.com', 'require_transfer_code' => false]],
            'system_periods' => ['1M' => 'Monthly', '1Y' => 'Every year'],
            'system_countries' => ['US' => 'United States'],
            'system_default_country' => 'US',
            'cart_get_currency' => ['code' => 'USD', 'conversion_rate' => 1],
            'cart_count' => 0,
            'cart_get' => $cart ?? ['promocode' => null, 'subtotal' => 0, 'discount' => 0, 'total' => 0, 'items' => [
                ['id' => 1, 'product_id' => 7, 'title' => 'Trial', 'type' => 'hosting', 'period' => '1Y', 'quantity' => 1, 'setup_price' => 0, 'discount_setup' => 0, 'total' => 0, 'discount_price' => 0],
            ]],
            'invoice_payment_methods' => $methods,
            'product_options' => $options,
            'client_required' => [],
            'client_custom_fields' => [],
        ]),
    ]);
}

/** @return array<string, mixed> the checkout page's script data */
function palisadeOrderLinkData(string $html): array
{
    preg_match('#<script nonce="test-nonce" type="application/json" data-bf-checkout-data>(.*?)</script>#s', $html, $match);

    return json_decode($match[1] ?? '{}', true, 512, JSON_THROW_ON_ERROR);
}

test('a promo code in the order link is applied through the promo box and kept through a sign-in', function (): void {
    $html = renderPalisadeOrderLink('mod_order_product.html.twig', ['period' => '1Y', 'promo' => 'FREETRIAL']);

    // checkout.js fills the promo box with the code and applies it (cart/add_item, cart/apply_promo), as a click on Apply does.
    expect(palisadeOrderLinkData($html)['promo'])->toBe('FREETRIAL')
        ->and((string) file_get_contents(PATH_THEMES . '/palisade/assets/src/js/checkout.js'))
        ->toContain("\$('[data-bf-promo-input]').value = data.promo;")
            ->toContain('let pending = !(Number(data.cartCount) > 0) || data.linkRedo ? 2 : 0;')
        // The sign-in and Google sign-up come back to this order with its cycle and code.
        ->and($html)->toContain('href="/login?back=%2Forder%2Ftrial%3Fperiod%3D1Y%26promo%3DFREETRIAL"')
        ->and($html)->toContain('order/trial?period=1Y&amp;promo=FREETRIAL');

    // A domain product goes to the cart page with the code, which applies it once through its promo box.
    expect(renderPalisadeOrderLink('mod_order_product.html.twig', ['promo' => 'FREETRIAL'], 'domain'))->toContain('data-redirect="/cart?promo=FREETRIAL"');
    $cart = renderPalisadeOrderLink('mod_cart_index.html.twig', ['promo' => 'FREETRIAL']);
    expect($cart)->toContain('data-bf-cart-promo data-bf-cart-promo-auto novalidate')
        ->and($cart)->toContain('name="promocode" value="FREETRIAL"')
        ->and((string) file_get_contents(PATH_THEMES . '/palisade/assets/src/js/cart.js'))->toContain("promoForm.dispatchEvent(new Event('submit'");
});

test('an unusable promo code in the order link is ignored without an error', function (): void {
    // A code the cart refuses only shows the promo box's message (applyPromo catches it); a malformed one is dropped here.
    $html = renderPalisadeOrderLink('mod_order_product.html.twig', ['promo' => ['FREETRIAL']]);
    expect(palisadeOrderLinkData($html)['promo'])->toBe('')
        ->and($html)->toContain('href="/login?back=%2Forder%2Ftrial%3Fperiod%3D1M"')
        ->and(renderPalisadeOrderLink('mod_order_product.html.twig', ['promo' => ['FREETRIAL']], 'domain'))->toContain('data-redirect="/cart"')
        ->and(renderPalisadeOrderLink('mod_cart_index.html.twig', ['promo' => ['FREETRIAL']]))->not->toContain('data-bf-cart-promo-auto');
});

test('the billing cycle in the order link is preselected', function (): void {
    $html = renderPalisadeOrderLink('mod_order_product.html.twig', ['period' => '1Y']);

    expect(palisadeOrderLinkData($html)['period'])->toBe('1Y')
        ->and($html)->toMatch('#class="bf-seg-item is-on" aria-pressed="true" data-cycle="1Y"#');
});

test('a billing cycle the product does not offer is ignored', function (): void {
    $html = renderPalisadeOrderLink('mod_order_product.html.twig', ['period' => '2Y']);

    expect(palisadeOrderLinkData($html)['period'])->toBe('1M')
        ->and($html)->toMatch('#class="bf-seg-item is-on" aria-pressed="true" data-cycle="1M"#')
        ->and(renderPalisadeOrderLink('mod_order_product.html.twig', ['period' => '2Y'], 'domain'))->not->toContain(' selected>');
});

test('a hosting plan is ordered on the checkout with its domain section; a domain product keeps the configure step (CF-146)', function (): void {
    $html = renderPalisadeOrderLink('mod_order_product.html.twig', ['period' => '1Y', 'promo' => 'FREETRIAL'], 'hosting', [
        'allow_domain_transfer' => false, 'allow_subdomain' => true, 'subdomain_base_domain' => 'example.net',
        'free_domain' => '1', 'free_transfer' => '0', 'free_tlds' => ['.com'], 'free_domain_periods' => ['1Y'],
    ]);
    $plan = strpos($html, 'id="bf-h-plan"');
    $start = strpos($html, '<section class="card bf-card bf-section cf-order-domain"');
    $section = substr($html, (int) $start, strpos($html, '</section>', (int) $start) - (int) $start);

    // The domain section follows the plan, with the choices the product allows and the domain[...] fields the cart reads.
    expect($plan)->toBeInt()->and($start)->toBeGreaterThan($plan)
        ->and($section)->toContain('data-cf-hosting-domain')
        ->toContain('data-domain-action="register"')
        ->toContain('data-domain-action="owndomain"')
        ->toContain('data-domain-action="subdomain"')
        ->not->toContain('data-domain-action="transfer"')
        ->toContain('name="domain[register_sld]"')
        ->toContain('<option value=".com">.com</option>')
        ->toContain('name="domain[register_years]"')
        ->toContain('name="domain[owndomain_sld]"')
        ->toContain('.example.net</span>')
        ->toContain('name="domain[action]" value="register"')
        ->toContain('window.ClientFenceDomainCaptcha')
        ->not->toContain(' style=')
        ->and($html)->not->toContain('data-redirect=');

    // checkout.js prices the domain line with the plan's free domain terms, as the cart does, and keeps a link's code.
    $data = palisadeOrderLinkData($html);
    expect($data['product']['freeDomain'])->toBe(['domain' => true, 'transfer' => false, 'tlds' => ['.com'], 'periods' => ['1Y'], 'renewals' => false])
        ->and($data['texts']['domainCheck'])->toBe('Check the domain to continue')
        ->and($data['period'])->toBe('1Y')
        ->and($data['promo'])->toBe('FREETRIAL');

    // A domain product is configured and goes to the cart page; other products have no domain section.
    $other = renderPalisadeOrderLink('mod_order_product.html.twig', []);
    expect(renderPalisadeOrderLink('mod_order_product.html.twig', [], 'domain'))->toContain('data-redirect="/cart"')->not->toContain('data-bf-checkout-data')
        ->and($other)->not->toContain('data-cf-hosting-domain')
        ->and(palisadeOrderLinkData($other)['product']['freeDomain'])->toBeNull();
});

test('a product configured on the order page with quantity selection opens for clients, whose product data has no stock fields', function (): void {
    expect(renderPalisadeOrderLink('mod_order_product.html.twig', [], 'domain', quantity: true))->toContain('id="config-next"');
});

test('the summary has a line for the domain renewal, free under the plan\'s free domain renewals (CF-165)', function (): void {
    $html = renderPalisadeOrderLink('mod_order_product.html.twig', [], 'hosting', [
        'free_domain' => '1', 'free_tlds' => [], 'free_domain_periods' => ['1Y'], 'free_domain_renewals' => '1',
    ]);
    $data = palisadeOrderLinkData($html);

    expect($html)->toContain('<span class="bf-hint" data-bf-domain-renew hidden></span>')
        ->and($data['product']['freeDomain']['renewals'])->toBeTrue()
        ->and($data['texts']['domainRenew'])->toBe('The domain renews at :amount a year.')
        ->and($data['texts']['domainRenewYears'])->toBe('The domain renews at :amount every :years years.')
        ->and($data['texts']['domainRenewFree'])->toBe('The domain renews free while this plan is active.');
});

test('a promo link reapplies its code without asking only over the plan and its own domain (CF-146)', function (): void {
    $plan = ['id' => 1, 'product_id' => 7, 'type' => 'hosting', 'domain' => ['action' => 'register', 'register_sld' => 'mine', 'register_tld' => '.com']];
    $ownDomain = ['id' => 2, 'product_id' => 3, 'type' => 'domain', 'register_sld' => 'mine', 'register_tld' => '.com'];
    $cart = fn (array $items): array => ['promocode' => 'FREETRIAL', 'items' => $items];
    $redo = fn (array $items): bool => palisadeOrderLinkData(renderPalisadeOrderLink('mod_order_product.html.twig', ['promo' => 'FREETRIAL'], 'hosting', [], $cart($items)))['linkRedo'];

    expect($redo([$plan, $ownDomain]))->toBeTrue()
        // A domain the client added on its own would be emptied with the cart: the link asks first.
        ->and($redo([$plan, $ownDomain, ['id' => 3, 'product_id' => 3, 'type' => 'domain']]))->toBeFalse()
        ->and($redo([['domain' => ['action' => 'owndomain']] + $plan, $ownDomain]))->toBeFalse()
        // The plan's own domain was removed and another one added: not the plan's, so the link asks first.
        ->and($redo([$plan, ['register_sld' => 'other'] + $ownDomain]))->toBeFalse();
});

test('a promo link also reapplies its code over the add-ons it selects itself, and asks first over any other (CF-700)', function (): void {
    $plan = ['id' => 1, 'product_id' => 7, 'type' => 'custom'];
    $addon = ['id' => 2, 'product_id' => 8, 'type' => 'custom', 'parent_id' => 7];
    $offered = ['title' => 'Extra', 'allow_quantity_select' => false, 'pricing' => ['type' => 'free']];
    $redo = fn (array ...$items): bool => palisadeOrderLinkData(renderPalisadeOrderLink(
        'mod_order_product.html.twig',
        ['promo' => 'FREETRIAL', 'addons' => [8 => ['selected' => '1']]],
        cart: ['promocode' => 'FREETRIAL', 'items' => $items],
        addons: [['id' => 8] + $offered, ['id' => 9] + $offered],
    ))['linkRedo'];

    expect($redo($plan, $addon))->toBeTrue()
        // An add-on the link does not select, one of another plan, or no plan: the link asks first.
        ->and($redo($plan, $addon, ['id' => 3, 'product_id' => 9] + $addon))->toBeFalse()
        ->and($redo($plan, ['parent_id' => 6] + $addon))->toBeFalse()
        ->and($redo($addon))->toBeFalse();
});

test('the checkout charges each setup fee once whatever the quantity, as the cart does (CF-701)', function (): void {
    expect((string) file_get_contents(PATH_THEMES . '/palisade/assets/src/js/checkout.js'))
        ->toContain('due += base.price * part * qty + Number(base.setup || 0);')
        ->toContain('due += line.price * part * qty + line.setup;')
        ->toContain('due += price.price * addonPart * q + Number(price.setup || 0);')
        ->not->toMatch('/setup\)* \* q/');
});

test('the checkout gives one free domain year for a free period in months, as the cart does (CF-757)', function (): void {
    expect((string) file_get_contents(PATH_THEMES . '/palisade/assets/src/js/checkout.js'))
        ->toMatch("/const freeYears = \\(cycle, years\\) => \\{\\s+if \\(cycle\\.includes\\('M'\\)\\) \\{\\s+return 1;/");
});

test('the checkout gives a free transfer by the ticked endings and periods, an empty list limiting none, as the cart does (CF-760)', function (): void {
    expect((string) file_get_contents(PATH_THEMES . '/palisade/assets/src/js/checkout.js'))
        ->toContain('const isFree = (register ? free.domain : free.transfer) && (!freeTlds.length || freeTlds.includes(chosen.tld))')
        ->toContain('&& (freePeriods.includes(cycle) || (!register && !freePeriods.length));')
        ->toContain('off = register ? registrationTotal(chosen.prices, freeYears(cycle, chosen.years)) : price;')
        ->toContain('const renewFree = !!free.renewals && !!isFree;');
});

test('the checkout counts the next renewal date in calendar units, not average months (CF-703)', function (): void {
    expect((string) file_get_contents(PATH_THEMES . '/palisade/assets/src/js/checkout.js'))
        ->toContain("renewAt.setMonth(renewAt.getMonth() + qty * (unit === 'Y' ? 12 : 1));")
        ->toContain("renewAt.setDate(renewAt.getDate() + qty * (unit === 'W' ? 7 : 1));")
        ->toContain('if (data.keepsRenewalDay !== false && renewAt.getDate() !== day) {')
        ->toMatch('/keepsRenewalDay !== false && [^{]+\{\s+renewAt\.setDate\(0\);/')
        ->not->toContain('30.4375');
});

// ClientFence (CF-239): a domain registration or transfer needs the registrant details (Cart\Service::REGISTRANT_FIELDS).
/** The registrant box of a page, or '' without one. */
function palisadeRegistrantBox(string $html): string
{
    $start = strpos($html, '<div data-cf-registrant');

    return $start === false ? '' : substr($html, $start, strpos($html, '</div></div>', $start) - $start);
}

test('a new client ordering a hosting plan gives the registrant details with the sign-up, shown for a registered or transferred domain', function (): void {
    $box = palisadeRegistrantBox(renderPalisadeOrderLink('mod_order_product.html.twig', [], 'hosting'));

    // Hidden until checkout.js sees a registration or transfer chosen in the domain section; the state is optional.
    // The hidden box has no display class: Bootstrap's .d-flex (!important) would win over [hidden].
    expect($box)->toStartWith('<div data-cf-registrant hidden><div class="d-flex flex-column gap-2 mt-3">')
        ->toContain('name="address_1" autocomplete="address-line1" maxlength="100" required')
        ->toContain('name="city" autocomplete="address-level2" maxlength="100" required')
        ->toContain('name="state" autocomplete="address-level1" maxlength="100">')
        ->toContain('name="postcode" autocomplete="postal-code" maxlength="100" required')
        ->toContain('<input type="hidden" name="phone_cc" value="">')
        ->toContain('class="form-control js-phone-input" id="cf-registrant-phone" type="tel" name="phone"')
        ->toContain('data-initial-country="us" required')
        // The sign-up has its own country field.
        ->not->toContain('name="country"')
        ->not->toContain(' style=');
    // A product without a domain section asks none of them.
    expect(palisadeRegistrantBox(renderPalisadeOrderLink('mod_order_product.html.twig', [])))->toBe('');

    $js = (string) file_get_contents(PATH_THEMES . '/palisade/assets/src/js/checkout.js');
    expect($js)->toContain("registrantBox.hidden = state.accountReady || !['register', 'transfer'].includes(registrantAction?.value);")
        ->toContain('Object.assign(account, registrant());')
        ->toContain("await api('client', 'profile/update', saved);")
        // A saved country that changes the tax shows the new total before the order (the client selects Pay again).
        ->toContain("setTax(await api('client', 'clientfence/tax'));")
        // A module's own phone field (data-cf-signup-phone) is hidden meanwhile, and the registrant's number is the one sent.
        ->toContain('field.hidden = registrantShown();')
        ->toMatch("#'\\[data-cf-signup-phone\\] \\[name\\]'\\)\\.forEach\\(\\(input\\) => \\{ account\\[input\\.name\\] = .*Object\\.assign\\(account, registrant\\(\\)\\);#s");
    // Each of the two fields keeps its own dial code.
    expect((string) file_get_contents(PATH_THEMES . '/palisade/assets/src/js/phone-input.js'))
        ->toContain('input.parentElement.querySelector(codeField) || form.querySelector(codeField)');
});

test('a signed-in client is asked only the registrant details the profile lacks, on the checkout and the cart page', function (): void {
    $client = fn (array $missing): array => [
        'profile_get' => ['first_name' => 'Ann', 'last_name' => 'Lee', 'country' => 'DE', 'balance' => 0, 'currency' => 'USD'],
        'clientfence_tax' => ['name' => '', 'rate' => 0],
        'client_balance_get_total' => 0,
        'cart_registrant_missing' => $missing,
    ];
    $checkout = palisadeRegistrantBox(renderPalisadeOrderLink('mod_order_product.html.twig', [], 'hosting', [], null, $client(['city', 'phone', 'country'])));
    expect($checkout)->toContain('data-cf-registrant hidden>')
        ->toContain('name="city"')
        ->toContain('data-initial-country="de" required')
        ->toContain('<select class="form-select" name="country" autocomplete="country" required>')
        ->not->toContain('name="address_1"')
        ->not->toContain('name="postcode"')
        ->not->toContain('name="state"');
    // A complete profile is asked nothing.
    expect(palisadeRegistrantBox(renderPalisadeOrderLink('mod_order_product.html.twig', [], 'hosting', [], null, $client([]))))->toBe('');

    // The cart page shows them (not hidden) when it holds a domain registration or transfer, never for an own domain.
    $line = ['product_id' => 3, 'title' => 'mine.com', 'type' => 'domain', 'period' => '1Y', 'quantity' => 1, 'setup_price' => 0, 'discount_setup' => 0, 'total' => 0, 'discount_price' => 0];
    $cart = fn (array ...$items): array => ['promocode' => null, 'subtotal' => 0, 'discount' => 0, 'total' => 0, 'items' => $items];
    $page = fn (array $items, array $missing): string => palisadeRegistrantBox(renderPalisadeOrderLink('mod_cart_index.html.twig', [], 'custom', [], $cart(...$items), $client($missing)));
    foreach (['register', 'transfer'] as $action) {
        expect($page([['id' => 2, 'action' => $action] + $line], ['postcode']))->toContain('data-cf-registrant>')
            ->toContain('name="postcode"')
            ->not->toContain('name="city"');
    }
    $hosting = ['id' => 1, 'product_id' => 7, 'title' => 'Plan', 'type' => 'hosting', 'domain' => ['action' => 'owndomain']] + $line;
    expect($page([$hosting], ['postcode']))->toBe('')
        ->and($page([['id' => 2, 'action' => 'register'] + $line], []))->toBe('')
        ->and((string) file_get_contents(PATH_THEMES . '/palisade/assets/src/js/cart.js'))
        ->toContain("await api('client', 'profile/update', saved);");
});

test('the domain cart restores the chosen payment method after a country changes the tax', function (): void {
    $cart = ['promocode' => null, 'subtotal' => 10, 'discount' => 0, 'total' => 10, 'items' => [
        ['id' => 1, 'title' => 'mine.com', 'type' => 'domain', 'action' => 'register', 'period' => '1Y', 'quantity' => 1, 'setup_price' => 0, 'total' => 10, 'discount_price' => 0],
    ]];
    $client = [
        'profile_get' => ['first_name' => 'Ann', 'last_name' => 'Lee', 'country' => 'DE', 'currency' => 'USD'],
        'clientfence_tax' => ['name' => 'VAT', 'rate' => 20],
        'client_balance_get_total' => 0,
        'cart_registrant_missing' => [],
    ];
    $method = ['converts' => false, 'quote' => null, 'tone' => 'blue'];
    $methods = [
        ['id' => 12, 'title' => 'PayPal', 'code' => 'PayPalEmail', 'manual' => false, 'mark' => 'PP'] + $method,
        ['id' => 23, 'title' => 'Bank transfer', 'code' => 'Banklink', 'manual' => true, 'mark' => 'BT'] + $method,
    ];
    $html = renderPalisadeOrderLink('mod_cart_index.html.twig', ['gateway' => '23'], cart: $cart, client: $client, methods: $methods);

    expect($html)->toContain('name="gateway_id" value="23" checked')
        ->not->toContain('name="gateway_id" value="12" checked');
});

/** A store whose prices include tax, on SQLite, with the real Invoice service; the client's country has `$rate` percent tax. */
function palisadeInclusiveTaxStore(float $rate = 0.0): Pimple\Container
{
    $di = new Pimple\Container();
    $di['dbal'] = Doctrine\DBAL\DriverManager::getConnection(['driver' => 'pdo_sqlite', 'memory' => true]);
    $di['dbal']->executeStatement('CREATE TABLE setting (param TEXT PRIMARY KEY, value TEXT)');
    $di['dbal']->executeStatement("INSERT INTO setting VALUES ('tax_enabled', '1'), ('tax_inclusive', '1')");
    $di['dbal']->executeStatement('CREATE TABLE invoice (id INTEGER PRIMARY KEY, tax_adjust REAL DEFAULT 0)');
    $di['dbal']->executeStatement("CREATE TABLE invoice_item (invoice_id INTEGER DEFAULT 1, type TEXT DEFAULT 'order', price REAL, quantity INTEGER, taxed INTEGER DEFAULT 0)");
    $client = new Model_Client();
    $client->loadBean(new Tests\Helpers\DummyBean());
    $di['db'] = Mockery::mock(ClientFence\Database::class);
    $di['db']->allows('load')->andReturn($client);
    $tax = Mockery::mock(ClientFence\Mod\Invoice\ServiceTax::class);
    $tax->allows('getLocationTaxRate')->andReturn($rate);
    $invoices = new ClientFence\Mod\Invoice\Service();
    $invoices->setDi($di);
    $di['mod_service'] = $di->protect(fn (string $module, string $sub = ''): object => $sub === 'Tax' ? $tax : $invoices);

    return $di;
}

test('the cart shows a client exempt from tax the total of the invoice, whose lines lose the tax one by one (GitHub #190)', function (float $rate, array $items, float $expected): void {
    $di = palisadeInclusiveTaxStore($rate);
    $cart = ['promocode' => null, 'subtotal' => 0, 'discount' => 0, 'total' => 0, 'items' => []];
    foreach ($items as $i => [$price, $quantity, $discount, $setup]) {
        $cart['items'][] = ['id' => $i, 'title' => 'Item', 'type' => 'hosting', 'period' => '1Y', 'quantity' => $quantity, 'price' => $price, 'total' => $price * $quantity, 'discount_price' => $discount, 'setup_price' => $setup, 'discount_setup' => 0];
        $cart['total'] += $price * $quantity - $discount + $setup;
        // The invoice's lines, as Cart\Service::createFromCart() makes them.
        foreach ([[$price, $quantity], [-$discount, 1], [$setup, 1]] as [$line, $count]) {
            $di['dbal']->insert('invoice_item', ['price' => $line, 'quantity' => $count]);
        }
    }
    $invoice = new Model_Invoice();
    $invoice->loadBean(new Tests\Helpers\DummyBean());
    [$invoice->id, $invoice->client_id, $invoice->taxrate] = [1, 5, '0'];
    // A cart with nothing to pay gets no invoice.
    if ($cart['total'] > 0) {
        $di['mod_service']('invoice')->applyInclusiveTax($invoice);
    }

    $html = renderPalisadeOrderLink('mod_cart_index.html.twig', [], cart: $cart, client: [
        'profile_get' => ['first_name' => 'Ann', 'last_name' => 'Lee', 'country' => 'PL', 'currency' => 'USD'],
        'clientfence_tax' => ['name' => '', 'rate' => 0.0, 'inclusive' => true, 'deduct' => $rate],
        'client_balance_get_total' => 0,
        'cart_registrant_missing' => [],
    ]);
    preg_match('#data-bf-cart-due[^>]*>\D*([\d.]+)</strong>#', $html, $due);

    expect(round((float) $di['dbal']->fetchOne('SELECT SUM(price * quantity) FROM invoice_item'), 2))->toBe($expected)
        ->and((float) ($due[1] ?? 0))->toBe($expected);
})->with([
    'two lines' => [23.0, [[4.99, 1, 0, 0], [190.99, 1, 0, 0]], 159.34],
    'a quantity' => [23.0, [[4.99, 2, 0, 0]], 8.12],
    'a discount and a setup fee' => [23.0, [[4.99, 2, 0.99, 9.99]], 15.44],
    'half a cent' => [20.0, [[9.99, 1, 0, 0]], 8.32],
    'a free order' => [20.0, [[3.33, 3, 9.99, 0]], 0.0],
]);

test('the order page takes the tax off the invoice lines too, with and without a promo code (GitHub #190)', function (): void {
    expect((string) file_get_contents(PATH_THEMES . '/palisade/assets/src/js/checkout.js'))
        ->toContain('halfEven(halfEven(price * rate * 100) / 100 * 100 / (100 + deduct) * 100) * qty')
        ->toContain('charges.push([unit * part, qty], [setup, 1]);')
        ->toContain('charges.push([price.price * addonPart, q], [Number(price.setup || 0), 1]);')
        ->toContain('charges.push([line.price, 1], [line.off, -1]);')
        ->toContain('[[item.price, item.quantity], [item.discount_price, -1], [item.setup_price - item.discount_setup, 1]]');
});

test('a visitor reads that prices include tax where they do, else that the invoice adds it (GitHub #190)', function (string $template): void {
    $added = 'Tax for your country, if any, is added on the invoice.';
    $di = palisadeInclusiveTaxStore();
    $api = new ClientFence\Mod\Clientfence\Api\Guest();
    $api->setDi($di);
    $page = fn (): string => renderPalisadeOrderLink($template, [], guest: ['clientfence_tax_enabled' => true, 'clientfence_prices_include_tax' => $api->prices_include_tax()]);

    expect($page())->toContain('>Prices include tax</span>')->not->toContain($added);
    $di['dbal']->update('setting', ['value' => '0'], ['param' => 'tax_inclusive']);
    expect($page())->toContain($added)->not->toContain('Prices include tax')
        ->and(renderPalisadeOrderLink($template, []))->not->toContain($added);
})->with(['mod_cart_index.html.twig', 'mod_order_product.html.twig']);

// CF-700: a link's quantity, options and add-ons, on the checkout (custom) and the configure step (domain).
/** @param array<string, mixed> $query */
function palisadeOrderLinkChoices(array $query, string $type): string
{
    $period = ['enabled' => true, 'price' => 1, 'setup' => 0];
    $addon = ['title' => 'Extra', 'icon_url' => '', 'description' => '', 'allow_quantity_select' => true, 'pricing' => ['type' => 'recurrent', 'recurrent' => ['1M' => $period, '1Y' => $period, '2Y' => ['enabled' => false] + $period]]];
    $values = [['id' => 33, 'title' => 'Small'], ['id' => 34, 'title' => 'Large']];

    return renderPalisadeOrderLink('mod_order_product.html.twig', $query, $type, quantity: true,
        addons: [['id' => 7] + $addon, ['id' => 8, 'allow_quantity_select' => false] + $addon],
        options: [
            ['id' => 12, 'code' => '', 'type' => 'radio', 'title' => 'Size', 'values' => $values],
            ['id' => 13, 'code' => '', 'type' => 'select', 'title' => 'Disk', 'values' => $values],
            ['id' => 14, 'code' => '', 'type' => 'yesno', 'title' => 'Backups', 'values' => [['id' => 40, 'title' => 'Backups']]],
            ['id' => 15, 'code' => '', 'type' => 'quantity', 'title' => 'IPs', 'unit' => '', 'qty_min' => 1, 'qty_max' => 5, 'values' => [['id' => 41, 'title' => 'IPs']]],
        ]);
}

/** @return array<string, mixed> the choices a page shows: what is checked or selected, and the numbers */
function palisadeOrderLinkShown(string $html): array
{
    $dom = new DOMDocument();
    @$dom->loadHTML('<?xml encoding="utf-8"?>' . $html);
    $xpath = new DOMXPath($dom);
    $shown = [];
    foreach ($xpath->query('//input[starts-with(@name, "options[") or starts-with(@name, "addons[") or @name="quantity"][@type="number" or @checked]') as $input) {
        $shown[$input->getAttribute('name')] = $input->getAttribute('value');
    }
    foreach ($xpath->query('//select[starts-with(@name, "options[") or starts-with(@name, "addons[")]/option[@selected]') as $option) {
        $shown[$option->parentNode->getAttribute('name')] = $option->getAttribute('value');
    }

    return $shown;
}

test('the quantity, options and add-ons in the order link are preselected and kept through a sign-in (CF-700)', function (): void {
    $query = ['period' => '1Y', 'quantity' => '2', 'options' => [12 => '34', 13 => '34', 14 => '1', 15 => '3'], 'addons' => [7 => ['selected' => '1', 'period' => '1Y', 'quantity' => '4']]];
    $options = ['options[12]' => '34', 'options[13]' => '34', 'options[14]' => '1', 'options[15]' => '3'];

    $html = palisadeOrderLinkChoices($query, 'custom');
    $addons = array_column(palisadeOrderLinkData($html)['addons'], null, 'id');
    expect(palisadeOrderLinkShown($html))->toEqual($options)
        ->and($html)->toContain('<input type="number" min="1" value="2"')
        ->and($addons[7]['on'])->toBeTrue()->and((int) $addons[7]['qty'])->toBe(4)
        ->and($addons[8]['on'])->toBeFalse()->and((int) $addons[8]['qty'])->toBe(1);
    preg_match('#href="/login\?back=([^"]+)"#', $html, $match);
    parse_str((string) parse_url(urldecode($match[1] ?? ''), PHP_URL_QUERY), $back);
    expect($back)->toEqual($query);

    expect(palisadeOrderLinkShown(palisadeOrderLinkChoices($query, 'domain')))->toEqual($options + [
        'quantity' => '2', 'addons[7][selected]' => '1', 'addons[7][period]' => '1Y', 'addons[7][quantity]' => '4', 'addons[8][selected]' => '0',
    ]);
});

test('a quantity, option or add-on the order link has wrong leaves the default (CF-700)', function (array $query): void {
    $options = ['options[12]' => '33', 'options[15]' => '1'];

    $html = palisadeOrderLinkChoices($query, 'custom');
    expect(palisadeOrderLinkShown($html))->toEqual($options)
        ->and($html)->toContain('<input type="number" min="1" value="1"')
        ->not->toContain('<b>x');
    foreach (palisadeOrderLinkData($html)['addons'] as $addon) {
        expect($addon['on'])->toBeFalse()->and($addon['qty'])->toBe(1);
    }

    $html = palisadeOrderLinkChoices($query, 'domain');
    expect(palisadeOrderLinkShown($html))->toEqual($options + [
        'quantity' => '1', 'addons[7][selected]' => '0', 'addons[7][quantity]' => '1', 'addons[8][selected]' => '0',
    ])->and($html)->not->toContain('<b>x');
})->with([
    'text where lists are expected' => [['quantity' => 'two', 'options' => '34', 'addons' => '1']],
    'lists where text is expected' => [['quantity' => ['2'], 'options' => array_fill(12, 4, ['34']), 'addons' => [7 => ['selected' => ['1'], 'period' => ['1Y'], 'quantity' => ['2']], 8 => '1']]],
    'not on offer' => [['quantity' => '0', 'options' => [12 => '99', 13 => '99', 14 => '2', 15 => '6', 77 => '1'], 'addons' => [7 => ['selected' => '2', 'period' => '2Y', 'quantity' => '-1'], 77 => ['selected' => '1']]]],
    'not whole or too large' => [['quantity' => '1.5', 'options' => [12 => '34.5', 13 => '1e1', 14 => '-1', 15 => '99999999999999999999'], 'addons' => [7 => ['quantity' => '99999999999999999999'], 8 => ['quantity' => '3']]]],
    'markup' => [['quantity' => '2"><b>x', 'options' => array_fill(12, 4, '34"><b>x'), 'addons' => [7 => ['selected' => '1"><b>x', 'period' => '1Y"><b>x', 'quantity' => "2\n"]]]],
]);

test('a yearly add-on of a product without a billing cycle is chosen in its own cycle (CF-844)', function (): void {
    $price = static fn (float $amount, bool $enabled = true): array => ['enabled' => $enabled, 'price' => $amount, 'setup' => 0];
    $addons = [
        ['id' => 8, 'title' => 'Updates', 'allow_quantity_select' => false, 'pricing' => ['type' => 'recurrent', 'recurrent' => ['1M' => $price(3, false), '1Y' => $price(29)]]],
        ['id' => 9, 'title' => 'Support', 'allow_quantity_select' => false, 'pricing' => ['type' => 'recurrent', 'recurrent' => ['1M' => $price(5), '1Y' => $price(50), '2Y' => $price(90, false)]]],
    ];
    $render = static fn (array $query, ?array $pricing): string => renderPalisadeOrderLink('mod_order_product.html.twig', $query, addons: $addons, pricing: $pricing);
    $once = ['type' => 'once', 'once' => ['price' => 100, 'setup' => 0]];
    $cycles = static fn (string $html): array => array_column(palisadeOrderLinkData($html)['addons'], 'period', 'id');

    // One cycle: nothing to choose. Several: the enabled ones, the shortest first, with a label naming the add-on.
    foreach ([$once, ['type' => 'free']] as $pricing) {
        $html = $render([], $pricing);
        expect($cycles($html))->toBe([8 => '1Y', 9 => '1M'])
            ->and($html)->not->toContain('id="bf-addon-cycle-8"')
            ->toContain('<label class="visually-hidden" for="bf-addon-cycle-9">Billing cycle: Support</label>')
            ->toContain('<select class="form-select" id="bf-addon-cycle-9" data-addon-cycle>')
            ->toMatch('#<option value="1M" selected>[^<]*5 / month</option>\s*<option value="1Y">[^<]*50 / year</option>\s*</select>#');
    }

    // An order link names the cycle; one the add-on does not offer leaves the first.
    $link = static fn (mixed $period): array => ['addons' => [9 => ['selected' => '1', 'period' => $period]]];
    expect($cycles($render($link('1Y'), $once))[9])->toBe('1Y')
        ->and($render($link('1Y'), $once))->toContain('<option value="1Y" selected>')
        ->and($cycles($render($link('2Y'), $once))[9])->toBe('1M')
        ->and($cycles($render($link(['1Y']), $once))[9])->toBe('1M');

    // A product with a cycle has its add-ons follow it, without a choice.
    expect($render([], null))->not->toContain('data-addon-cycle');
    expect((string) file_get_contents(PATH_THEMES . '/palisade/assets/src/js/checkout.js'))
        ->toContain('const addonCycle = (addon, cycle) => (recurrent ? cycle : state.addons[addon.id].cycle);')
        ->toContain('addons[addon.id].period = addonCycle(addon, state.cycle);')
        // The renewals are said per cycle, a promo code's off the lines of the same one.
        ->toContain('const lines = renewals.filter(([, , at]) => at === cycle);');
});
