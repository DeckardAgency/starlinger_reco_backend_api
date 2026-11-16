<?php

declare(strict_types=1);

namespace App\Tests\Functional;

use App\Entity\Address;
use App\Entity\Client;
use App\Entity\ClientProductPrice;
use App\Entity\Country;
use App\Entity\DeliveryPrice;
use App\Entity\DeliveryType;
use App\Entity\Discount;
use App\Entity\Documentation;
use App\Entity\DocumentationRevision;
use App\Entity\FuelSurcharge;
use App\Entity\ImportManual;
use App\Entity\ImportManualStatus;
use App\Entity\ImportManualType;
use App\Entity\MediaItem;
use App\Entity\Order;
use App\Entity\OrderInfoMessage;
use App\Entity\OrderInfoRequest;
use App\Entity\OrderItem;
use App\Entity\OrderLog;
use App\Entity\PackagingPrice;
use App\Entity\PaymentType;
use App\Entity\Product;
use App\Entity\ProductDiscount;
use App\Entity\ProductGroup;
use App\Entity\ProductProductLink;
use App\Entity\SupportTicket;
use App\Entity\TaxType;
use App\Entity\TrackingEvent;
use App\Entity\User;
use App\Entity\UserInvitation;
use App\Entity\Warehouse;
use App\Enum\ProductLinkRelationType;
use Doctrine\DBAL\Connection;
use Doctrine\ORM\EntityManagerInterface;
use Lexik\Bundle\JWTAuthenticationBundle\Services\JWTTokenManagerInterface;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\HttpFoundation\File\UploadedFile;
use Symfony\Component\Routing\RouterInterface;

/**
 * Authorization matrix: every route under /api against every kind of caller.
 *
 * MATRIX is the single place to read who may call what. Each row names a route of
 * the router, the request to send and the expected status per actor, in the order
 * of ACTORS. Write operations whose route accepts a format suffix are sent a second
 * time with ".jsonld" and must answer the same.
 *
 * The actors:
 *  - anonymous:   no credentials;
 *  - client:      ROLE_CLIENT of client A, owner of the fixture order, draft and ticket;
 *  - clientAdmin: ROLE_CLIENT_ADMIN of client A;
 *  - finance:     ROLE_FINANCE of client A (notification-only role, no webshop writes);
 *  - agent:       ROLE_USER_CLIENT_AGENT of an agent company that manages client A;
 *  - admin:       ROLE_ADMIN without a client.
 *
 * Every tenant-owned fixture belongs to client A. For the agent these are records
 * of a managed client: readable where the design says so (addresses), otherwise
 * outside its scope (404 on item lookups, 403 where a role check comes first).
 *
 * testEveryApiRouteHasAMatrixRow fails when a route is added without a row here.
 *
 * Fixtures are shared by the whole class (created on first use, removed in
 * tearDownAfterClass); rows created by a request are removed in tearDown. All of
 * them carry the per-run suffix.
 */
final class AuthorizationMatrixApiTest extends WebTestCase
{
    private const ACTORS = ['anonymous', 'client', 'clientAdmin', 'finance', 'agent', 'admin'];

    /**
     * Expectation "authorized": the caller got past authentication and authorization
     * (anything but 401/403). Used where a fully valid request is disproportionate
     * for this test or depends on the machine (file uploads, the PDF binary), so the status behind the
     * access check is not pinned.
     */
    private const OK = 'authorized';

    private const READ_ANY_USER = [401, 200, 200, 200, 200, 200];
    private const READ_ADMIN = [401, 403, 403, 403, 403, 200];
    private const CREATE_ADMIN = [401, 403, 403, 403, 403, 201];
    private const UPDATE_ADMIN = [401, 403, 403, 403, 403, 200];
    private const DELETE_ADMIN = [401, 403, 403, 403, 403, 204];
    /** Public endpoint: the same answer with or without credentials. */
    private const PUBLIC_200 = [200, 200, 200, 200, 200, 200];
    private const PUBLIC_400 = [400, 400, 400, 400, 400, 400];
    private const PUBLIC_401 = [401, 401, 401, 401, 401, 401];

    /**
     * route name [| variant label] => [method, url, body, expected status per actor].
     *
     * Url placeholders: {name} is a shared fixture, {+name} a fixture created for
     * that single request (targets of deletes and other one-way operations).
     * Body: null, a literal array, or the name of a payload built in payload().
     *
     *                                                          anon  client cAdmin finance agent admin
     */
    private const MATRIX = [
        // --- addresses -----------------------------------------------------------------
        '_api_/addresses{._format}_get_collection' => ['GET', '/api/v1/addresses', null, self::READ_ANY_USER],
        '_api_/addresses{._format}_post' => ['POST', '/api/v1/addresses', 'address', [401, 201, 201, 403, 403, 201]],
        '_api_/addresses/{id}{._format}_get' => ['GET', '/api/v1/addresses/{address}', null, self::READ_ANY_USER],
        '_api_/addresses/{id}{._format}_put' => ['PUT', '/api/v1/addresses/{address}', 'address', [401, 200, 200, 403, 403, 200]],
        '_api_/addresses/{id}{._format}_patch' => ['PATCH', '/api/v1/addresses/{address}', ['city' => 'Matrix City'], [401, 200, 200, 403, 403, 200]],
        '_api_/addresses/{id}{._format}_delete' => ['DELETE', '/api/v1/addresses/{+address}', null, [401, 204, 204, 403, 403, 204]],
        '_api_/clients/{clientId}/addresses_get_collection' => ['GET', '/api/v1/clients/{clientA}/addresses', null, self::READ_ANY_USER],
        '_api_/clients/{clientId}/addresses_post' => ['POST', '/api/v1/clients/{clientA}/addresses', 'address', self::CREATE_ADMIN],

        // --- clients -------------------------------------------------------------------
        '_api_/clients{._format}_get_collection' => ['GET', '/api/v1/clients', null, self::READ_ANY_USER],
        '_api_/clients{._format}_post' => ['POST', '/api/v1/clients', 'client', self::CREATE_ADMIN],
        // The agent reads its managed clients through /agent/managed-clients, not here.
        '_api_/clients/{id}{._format}_get' => ['GET', '/api/v1/clients/{clientA}', null, [401, 200, 200, 200, 403, 200]],
        '_api_/clients/{id}{._format}_put' => ['PUT', '/api/v1/clients/{+newClient}', 'client', self::UPDATE_ADMIN],
        '_api_/clients/{id}{._format}_patch' => ['PATCH', '/api/v1/clients/{clientA}', ['description' => 'Matrix'], self::UPDATE_ADMIN],
        '_api_/clients/{id}{._format}_delete' => ['DELETE', '/api/v1/clients/{+newClient}', null, self::DELETE_ADMIN],
        'agent_managed_clients' => ['GET', '/api/v1/agent/managed-clients', null, [401, 403, 403, 403, 200, 403]],
        'clients_export_excel' => ['GET', '/api/clients/export/excel', null, self::READ_ADMIN],

        // --- client product prices -----------------------------------------------------
        '_api_/client_product_prices{._format}_get_collection' => ['GET', '/api/v1/client_product_prices', null, self::READ_ANY_USER],
        '_api_/client_product_prices{._format}_post' => ['POST', '/api/v1/client_product_prices', 'clientProductPrice', self::CREATE_ADMIN],
        '_api_/client_product_prices/{id}{._format}_get' => ['GET', '/api/v1/client_product_prices/{clientProductPrice}', null, [401, 200, 200, 200, 404, 200]],
        '_api_/client_product_prices/{id}{._format}_put' => ['PUT', '/api/v1/client_product_prices/{clientProductPrice}', 'clientProductPrice', self::UPDATE_ADMIN],
        '_api_/client_product_prices/{id}{._format}_patch' => ['PATCH', '/api/v1/client_product_prices/{clientProductPrice}', ['price' => 6.5], self::UPDATE_ADMIN],
        '_api_/client_product_prices/{id}{._format}_delete' => ['DELETE', '/api/v1/client_product_prices/{+clientProductPrice}', null, self::DELETE_ADMIN],
        'api_client_products' => ['GET', '/api/v1/client/{clientA}/products', null, [401, 200, 200, 200, 403, 200]],
        'api_current_client_products' => ['GET', '/api/v1/client/products', null, [401, 200, 200, 200, 200, 403]],
        'api_set_client_product_price' => ['POST', '/api/v1/client/{clientA}/products/{product}/price', ['price' => 7.5], self::UPDATE_ADMIN],

        // --- master data: any authenticated user reads, only admins write ---------------
        '_api_/countries{._format}_get_collection' => ['GET', '/api/v1/countries', null, self::READ_ANY_USER],
        '_api_/countries{._format}_post' => ['POST', '/api/v1/countries', 'country', self::CREATE_ADMIN],
        '_api_/countries/{id}{._format}_get' => ['GET', '/api/v1/countries/{country}', null, self::READ_ANY_USER],
        '_api_/countries/{id}{._format}_put' => ['PUT', '/api/v1/countries/{+country}', 'country', self::UPDATE_ADMIN],
        '_api_/countries/{id}{._format}_patch' => ['PATCH', '/api/v1/countries/{country}', ['name' => 'Matrix Land'], self::UPDATE_ADMIN],
        '_api_/countries/{id}{._format}_delete' => ['DELETE', '/api/v1/countries/{+country}', null, self::DELETE_ADMIN],

        '_api_/delivery_prices{._format}_get_collection' => ['GET', '/api/v1/delivery_prices', null, self::READ_ANY_USER],
        '_api_/delivery_prices{._format}_post' => ['POST', '/api/v1/delivery_prices', 'deliveryPrice', self::CREATE_ADMIN],
        '_api_/delivery_prices/{id}{._format}_get' => ['GET', '/api/v1/delivery_prices/{deliveryPrice}', null, self::READ_ANY_USER],
        '_api_/delivery_prices/{id}{._format}_put' => ['PUT', '/api/v1/delivery_prices/{deliveryPrice}', 'deliveryPrice', self::UPDATE_ADMIN],
        '_api_/delivery_prices/{id}{._format}_patch' => ['PATCH', '/api/v1/delivery_prices/{deliveryPrice}', ['priceBase' => '2.00'], self::UPDATE_ADMIN],
        '_api_/delivery_prices/{id}{._format}_delete' => ['DELETE', '/api/v1/delivery_prices/{+deliveryPrice}', null, self::DELETE_ADMIN],

        '_api_/delivery_types{._format}_get_collection' => ['GET', '/api/v1/delivery_types', null, self::READ_ANY_USER],
        '_api_/delivery_types{._format}_post' => ['POST', '/api/v1/delivery_types', 'named', self::CREATE_ADMIN],
        '_api_/delivery_types/{id}{._format}_get' => ['GET', '/api/v1/delivery_types/{deliveryType}', null, self::READ_ANY_USER],
        '_api_/delivery_types/{id}{._format}_put' => ['PUT', '/api/v1/delivery_types/{deliveryType}', 'named', self::UPDATE_ADMIN],
        '_api_/delivery_types/{id}{._format}_patch' => ['PATCH', '/api/v1/delivery_types/{deliveryType}', ['color' => '#123456'], self::UPDATE_ADMIN],
        '_api_/delivery_types/{id}{._format}_delete' => ['DELETE', '/api/v1/delivery_types/{+deliveryType}', null, self::DELETE_ADMIN],
        'delivery_cost_calculate' => ['GET', '/api/v1/delivery-cost/calculate?countryId={country}&weight=1', null, self::READ_ANY_USER],

        '_api_/discounts{._format}_get_collection' => ['GET', '/api/v1/discounts', null, self::READ_ANY_USER],
        '_api_/discounts{._format}_post' => ['POST', '/api/v1/discounts', 'discount', self::CREATE_ADMIN],
        '_api_/discounts/{id}{._format}_get' => ['GET', '/api/v1/discounts/{discount}', null, self::READ_ANY_USER],
        '_api_/discounts/{id}{._format}_put' => ['PUT', '/api/v1/discounts/{discount}', 'discount', self::UPDATE_ADMIN],
        '_api_/discounts/{id}{._format}_patch' => ['PATCH', '/api/v1/discounts/{discount}', ['adjustmentPercent' => '-6.00'], self::UPDATE_ADMIN],
        '_api_/discounts/{id}{._format}_delete' => ['DELETE', '/api/v1/discounts/{+discount}', null, self::DELETE_ADMIN],

        '_api_/fuel_surcharges{._format}_get_collection' => ['GET', '/api/v1/fuel_surcharges', null, self::READ_ANY_USER],
        '_api_/fuel_surcharges{._format}_post' => ['POST', '/api/v1/fuel_surcharges', 'named', self::CREATE_ADMIN],
        '_api_/fuel_surcharges/{id}{._format}_get' => ['GET', '/api/v1/fuel_surcharges/{fuelSurcharge}', null, self::READ_ANY_USER],
        '_api_/fuel_surcharges/{id}{._format}_put' => ['PUT', '/api/v1/fuel_surcharges/{fuelSurcharge}', 'named', self::UPDATE_ADMIN],
        '_api_/fuel_surcharges/{id}{._format}_patch' => ['PATCH', '/api/v1/fuel_surcharges/{fuelSurcharge}', ['fuelSurcharge' => '1.10'], self::UPDATE_ADMIN],
        '_api_/fuel_surcharges/{id}{._format}_delete' => ['DELETE', '/api/v1/fuel_surcharges/{+fuelSurcharge}', null, self::DELETE_ADMIN],

        '_api_/import_manuals{._format}_get_collection' => ['GET', '/api/v1/import_manuals', null, self::READ_ANY_USER],
        '_api_/import_manuals{._format}_post' => ['POST', '/api/v1/import_manuals', 'importManual', self::CREATE_ADMIN],
        '_api_/import_manuals/{id}{._format}_get' => ['GET', '/api/v1/import_manuals/{importManual}', null, self::READ_ANY_USER],
        '_api_/import_manuals/{id}{._format}_put' => ['PUT', '/api/v1/import_manuals/{importManual}', 'importManual', self::UPDATE_ADMIN],
        '_api_/import_manuals/{id}{._format}_patch' => ['PATCH', '/api/v1/import_manuals/{importManual}', ['rowsImported' => 3], self::UPDATE_ADMIN],
        '_api_/import_manuals/{id}{._format}_delete' => ['DELETE', '/api/v1/import_manuals/{+importManual}', null, self::DELETE_ADMIN],

        '_api_/import_manual_statuses{._format}_get_collection' => ['GET', '/api/v1/import_manual_statuses', null, self::READ_ANY_USER],
        '_api_/import_manual_statuses{._format}_post' => ['POST', '/api/v1/import_manual_statuses', 'named', self::CREATE_ADMIN],
        '_api_/import_manual_statuses/{id}{._format}_get' => ['GET', '/api/v1/import_manual_statuses/{importManualStatus}', null, self::READ_ANY_USER],
        '_api_/import_manual_statuses/{id}{._format}_put' => ['PUT', '/api/v1/import_manual_statuses/{importManualStatus}', 'named', self::UPDATE_ADMIN],
        '_api_/import_manual_statuses/{id}{._format}_patch' => ['PATCH', '/api/v1/import_manual_statuses/{importManualStatus}', 'named', self::UPDATE_ADMIN],
        '_api_/import_manual_statuses/{id}{._format}_delete' => ['DELETE', '/api/v1/import_manual_statuses/{+importManualStatus}', null, self::DELETE_ADMIN],

        '_api_/import_manual_types{._format}_get_collection' => ['GET', '/api/v1/import_manual_types', null, self::READ_ANY_USER],
        '_api_/import_manual_types{._format}_post' => ['POST', '/api/v1/import_manual_types', 'named', self::CREATE_ADMIN],
        '_api_/import_manual_types/{id}{._format}_get' => ['GET', '/api/v1/import_manual_types/{importManualType}', null, self::READ_ANY_USER],
        '_api_/import_manual_types/{id}{._format}_put' => ['PUT', '/api/v1/import_manual_types/{importManualType}', 'named', self::UPDATE_ADMIN],
        '_api_/import_manual_types/{id}{._format}_patch' => ['PATCH', '/api/v1/import_manual_types/{importManualType}', 'named', self::UPDATE_ADMIN],
        '_api_/import_manual_types/{id}{._format}_delete' => ['DELETE', '/api/v1/import_manual_types/{+importManualType}', null, self::DELETE_ADMIN],

        '_api_/packaging_prices{._format}_get_collection' => ['GET', '/api/v1/packaging_prices', null, self::READ_ANY_USER],
        '_api_/packaging_prices{._format}_post' => ['POST', '/api/v1/packaging_prices', 'packagingPrice', self::CREATE_ADMIN],
        '_api_/packaging_prices/{id}{._format}_get' => ['GET', '/api/v1/packaging_prices/{packagingPrice}', null, self::READ_ANY_USER],
        '_api_/packaging_prices/{id}{._format}_put' => ['PUT', '/api/v1/packaging_prices/{packagingPrice}', 'packagingPrice', self::UPDATE_ADMIN],
        '_api_/packaging_prices/{id}{._format}_patch' => ['PATCH', '/api/v1/packaging_prices/{packagingPrice}', ['priceBase' => '2.00'], self::UPDATE_ADMIN],
        '_api_/packaging_prices/{id}{._format}_delete' => ['DELETE', '/api/v1/packaging_prices/{+packagingPrice}', null, self::DELETE_ADMIN],

        '_api_/payment_types{._format}_get_collection' => ['GET', '/api/v1/payment_types', null, self::READ_ANY_USER],
        '_api_/payment_types{._format}_post' => ['POST', '/api/v1/payment_types', 'named', self::CREATE_ADMIN],
        '_api_/payment_types/{id}{._format}_get' => ['GET', '/api/v1/payment_types/{paymentType}', null, self::READ_ANY_USER],
        '_api_/payment_types/{id}{._format}_put' => ['PUT', '/api/v1/payment_types/{paymentType}', 'named', self::UPDATE_ADMIN],
        '_api_/payment_types/{id}{._format}_patch' => ['PATCH', '/api/v1/payment_types/{paymentType}', ['color' => '#123456'], self::UPDATE_ADMIN],
        '_api_/payment_types/{id}{._format}_delete' => ['DELETE', '/api/v1/payment_types/{+paymentType}', null, self::DELETE_ADMIN],

        '_api_/tax_types{._format}_get_collection' => ['GET', '/api/v1/tax_types', null, self::READ_ANY_USER],
        '_api_/tax_types{._format}_post' => ['POST', '/api/v1/tax_types', 'taxType', self::CREATE_ADMIN],
        '_api_/tax_types/{id}{._format}_get' => ['GET', '/api/v1/tax_types/{taxType}', null, self::READ_ANY_USER],
        '_api_/tax_types/{id}{._format}_put' => ['PUT', '/api/v1/tax_types/{taxType}', 'taxType', self::UPDATE_ADMIN],
        '_api_/tax_types/{id}{._format}_patch' => ['PATCH', '/api/v1/tax_types/{taxType}', ['percent' => '21.00'], self::UPDATE_ADMIN],
        '_api_/tax_types/{id}{._format}_delete' => ['DELETE', '/api/v1/tax_types/{+taxType}', null, self::DELETE_ADMIN],

        '_api_/warehouses{._format}_get_collection' => ['GET', '/api/v1/warehouses', null, self::READ_ANY_USER],
        '_api_/warehouses{._format}_post' => ['POST', '/api/v1/warehouses', 'named', self::CREATE_ADMIN],
        '_api_/warehouses/{id}{._format}_get' => ['GET', '/api/v1/warehouses/{warehouse}', null, self::READ_ANY_USER],
        '_api_/warehouses/{id}{._format}_put' => ['PUT', '/api/v1/warehouses/{warehouse}', 'named', self::UPDATE_ADMIN],
        '_api_/warehouses/{id}{._format}_patch' => ['PATCH', '/api/v1/warehouses/{warehouse}', ['city' => 'Matrix City'], self::UPDATE_ADMIN],
        '_api_/warehouses/{id}{._format}_delete' => ['DELETE', '/api/v1/warehouses/{+warehouse}', null, self::DELETE_ADMIN],

        // --- products ------------------------------------------------------------------
        '_api_/products/{id}{._format}_get' => ['GET', '/api/v1/products/{product}', null, self::READ_ANY_USER],
        '_api_/products{._format}_get_collection' => ['GET', '/api/v1/products', null, self::READ_ANY_USER],
        'export_excel' => ['GET', '/api/v1/products/export/excel', null, self::READ_ADMIN],
        'api_products_export_excel' => ['GET', '/api/products/export/excel', null, self::READ_ADMIN],
        'products_random' => ['GET', '/api/v1/products/random', null, self::READ_ANY_USER],
        '_api_/products{._format}_post' => ['POST', '/api/v1/products', 'product', self::CREATE_ADMIN],
        '_api_/products/{id}{._format}_put' => ['PUT', '/api/v1/products/{+product}', 'product', self::UPDATE_ADMIN],
        '_api_/products/{id}{._format}_patch' => ['PATCH', '/api/v1/products/{product}', ['unit' => 'pcs'], self::UPDATE_ADMIN],
        '_api_/products/{id}{._format}_delete' => ['DELETE', '/api/v1/products/{+product}', null, self::DELETE_ADMIN],

        '_api_/product_discounts{._format}_get_collection' => ['GET', '/api/v1/product_discounts', null, self::READ_ANY_USER],
        '_api_/product_discounts{._format}_post' => ['POST', '/api/v1/product_discounts', 'productDiscount', self::CREATE_ADMIN],
        '_api_/product_discounts/{id}{._format}_get' => ['GET', '/api/v1/product_discounts/{productDiscount}', null, self::READ_ANY_USER],
        '_api_/product_discounts/{id}{._format}_put' => ['PUT', '/api/v1/product_discounts/{productDiscount}', 'productDiscount', self::UPDATE_ADMIN],
        '_api_/product_discounts/{id}{._format}_patch' => ['PATCH', '/api/v1/product_discounts/{productDiscount}', ['rebate' => '3.00'], self::UPDATE_ADMIN],
        '_api_/product_discounts/{id}{._format}_delete' => ['DELETE', '/api/v1/product_discounts/{+productDiscount}', null, self::DELETE_ADMIN],

        '_api_/product_groups{._format}_get_collection' => ['GET', '/api/v1/product_groups', null, self::READ_ANY_USER],
        '_api_/product_groups{._format}_post' => ['POST', '/api/v1/product_groups', 'named', self::CREATE_ADMIN],
        '_api_/product_groups/{id}{._format}_get' => ['GET', '/api/v1/product_groups/{productGroup}', null, self::READ_ANY_USER],
        '_api_/product_groups/{id}{._format}_put' => ['PUT', '/api/v1/product_groups/{+productGroup}', 'named', self::UPDATE_ADMIN],
        '_api_/product_groups/{id}{._format}_patch' => ['PATCH', '/api/v1/product_groups/{productGroup}', ['description' => 'Matrix'], self::UPDATE_ADMIN],
        '_api_/product_groups/{id}{._format}_delete' => ['DELETE', '/api/v1/product_groups/{+productGroup}', null, self::DELETE_ADMIN],

        '_api_/product_product_links{._format}_get_collection' => ['GET', '/api/v1/product_product_links', null, self::READ_ANY_USER],
        '_api_/product_product_links{._format}_post' => ['POST', '/api/v1/product_product_links', 'productLink', self::CREATE_ADMIN],
        '_api_/product_product_links/{id}{._format}_get' => ['GET', '/api/v1/product_product_links/{productLink}', null, self::READ_ANY_USER],
        '_api_/product_product_links/{id}{._format}_put' => ['PUT', '/api/v1/product_product_links/{+productLink}', 'productLink', self::UPDATE_ADMIN],
        '_api_/product_product_links/{id}{._format}_patch' => ['PATCH', '/api/v1/product_product_links/{productLink}', ['ord' => 2], self::UPDATE_ADMIN],
        '_api_/product_product_links/{id}{._format}_delete' => ['DELETE', '/api/v1/product_product_links/{+productLink}', null, self::DELETE_ADMIN],

        // --- documentation -------------------------------------------------------------
        '_api_/documentations/{id}{._format}_get' => ['GET', '/api/v1/documentations/{documentation}', null, self::READ_ANY_USER],
        '_api_/documentations{._format}_get_collection' => ['GET', '/api/v1/documentations', null, self::READ_ANY_USER],
        '_api_/documentations{._format}_post' => ['POST', '/api/v1/documentations', 'documentation', self::CREATE_ADMIN],
        '_api_/documentations/{id}{._format}_put' => ['PUT', '/api/v1/documentations/{+documentation}', 'documentation', self::UPDATE_ADMIN],
        '_api_/documentations/{id}{._format}_patch' => ['PATCH', '/api/v1/documentations/{documentation}', ['category' => 'Matrix'], self::UPDATE_ADMIN],
        '_api_/documentations/{id}{._format}_delete' => ['DELETE', '/api/v1/documentations/{+documentation}', null, self::DELETE_ADMIN],
        '_api_/documentation_revisions/{id}{._format}_get' => ['GET', '/api/v1/documentation_revisions/{revision}', null, self::READ_ANY_USER],
        '_api_/documentation_revisions{._format}_get_collection' => ['GET', '/api/v1/documentation_revisions', null, self::READ_ANY_USER],
        '_api_/documentations/{documentationId}/revisions_get_collection' => ['GET', '/api/v1/documentations/{documentation}/revisions', null, self::READ_ANY_USER],
        'api_documentation_restore' => ['POST', '/api/v1/documentations/{documentation}/restore/{revision}', null, self::UPDATE_ADMIN],
        'api_documentation_categories' => ['GET', '/api/v1/documentations/categories', null, self::READ_ANY_USER],
        // An upload without a file: admins get past the access check to the 400.
        'documentation_upload_media' => ['POST', '/api/v1/documentations/{documentation}/media', null, [401, 403, 403, 403, 403, self::OK]],
        'documentation_get_media' => ['GET', '/api/v1/documentations/{documentation}/media', null, self::READ_ANY_USER],
        'documentation_delete_media' => ['DELETE', '/api/v1/documentations/{documentation}/media/{+documentationMedia}', null, self::DELETE_ADMIN],

        // --- media items: admin only, reads included -----------------------------------
        '_api_/media_items/{id}{._format}_get' => ['GET', '/api/v1/media_items/{mediaItem}', null, self::READ_ADMIN],
        '_api_/media_items{._format}_get_collection' => ['GET', '/api/v1/media_items', null, self::READ_ADMIN],
        // An upload without a file: admins get past the access check to the 400.
        '_api_/media_items{._format}_post' => ['POST', '/api/v1/media_items', null, [401, 403, 403, 403, 403, self::OK]],
        '_api_/media_items/{id}{._format}_delete' => ['DELETE', '/api/v1/media_items/{+mediaItem}', null, self::DELETE_ADMIN],
        '_api_/media_items/{id}{._format}_patch' => ['PATCH', '/api/v1/media_items/{mediaItem}', ['filename' => 'matrix.jpg'], self::UPDATE_ADMIN],

        // --- orders --------------------------------------------------------------------
        '_api_/orders/{id}{._format}_get' => ['GET', '/api/v1/orders/{order}', null, [401, 200, 200, 200, 404, 200]],
        '_api_/orders{._format}_get_collection' => ['GET', '/api/v1/orders', null, self::READ_ANY_USER],
        // Self-scoped exports: everyone gets a file with the orders they may see.
        '_api_/orders/export/excel_get_collection' => ['GET', '/api/v1/orders/export/excel', null, self::READ_ANY_USER],
        'orders_export_excel' => ['GET', '/api/orders/export/excel', null, self::READ_ANY_USER],
        // The PDF is for the user who placed the order and for admins (OrderVoter::VIEW).
        'order_export_pdf' => ['GET', '/api/v1/orders/{order}/export/pdf', null, [401, self::OK, 403, 403, 403, self::OK]],
        '_api_/orders{._format}_post' => ['POST', '/api/v1/orders', 'order', [401, 201, 201, 403, 201, 201]],
        '_api_/orders/{id}{._format}_put' => ['PUT', '/api/v1/orders/{draft}', 'order', [401, 200, 200, 403, 404, 200]],
        '_api_/orders/{id}{._format}_patch' => ['PATCH', '/api/v1/orders/{draft}', ['notes' => 'Matrix'], [401, 200, 200, 403, 404, 200]],
        '_api_/orders/{id}{._format}_delete' => ['DELETE', '/api/v1/orders/{+draft}', null, [401, 204, 204, 403, 404, 204]],
        'order_checkout' => ['POST', '/api/v1/orders/checkout', 'checkout', [401, 201, 201, 403, 201, 201]],
        '_api_/drafts_get_collection' => ['GET', '/api/v1/drafts', null, self::READ_ANY_USER],
        // Drafts are personal: only the user who owns the draft may save or submit it.
        '_api_/orders/{id}/save-draft_post' => ['POST', '/api/v1/orders/{draft}/save-draft', [], [401, 201, 403, 403, 403, 403]],
        '_api_/orders/{id}/submit_post' => ['POST', '/api/v1/orders/{+draft}/submit', [], [401, 201, 403, 403, 403, 403]],
        // No carrier is called for an order without a tracking number.
        'order_tracking_refresh' => ['POST', '/api/v1/orders/{order}/tracking/refresh', null, self::UPDATE_ADMIN],

        '_api_/order_items/{id}{._format}_get' => ['GET', '/api/v1/order_items/{orderItem}', null, [401, 200, 200, 200, 404, 200]],
        '_api_/order_items{._format}_get_collection' => ['GET', '/api/v1/order_items', null, self::READ_ANY_USER],
        '_api_/order_logs/{id}{._format}_get' => ['GET', '/api/v1/order_logs/{orderLog}', null, [401, 200, 200, 200, 404, 200]],
        '_api_/order_logs{._format}_get_collection' => ['GET', '/api/v1/order_logs', null, self::READ_ANY_USER],

        '_api_/order_info_requests/{id}{._format}_get' => ['GET', '/api/v1/order_info_requests/{infoRequest}', null, [401, 200, 200, 200, 404, 200]],
        '_api_/order_info_requests{._format}_get_collection' => ['GET', '/api/v1/order_info_requests', null, self::READ_ANY_USER],
        '_api_/order_info_requests{._format}_post' => ['POST', '/api/v1/order_info_requests', 'infoRequest', self::CREATE_ADMIN],
        '_api_/order_info_requests/{id}{._format}_patch' => ['PATCH', '/api/v1/order_info_requests/{infoRequest}', ['status' => 'responded'], [401, 200, 200, 403, 404, 200]],
        '_api_/order_info_requests/{id}{._format}_delete' => ['DELETE', '/api/v1/order_info_requests/{+infoRequest}', null, [401, 403, 403, 403, 404, 204]],
        '_api_/orders/{orderId}/info-requests_get_collection' => ['GET', '/api/v1/orders/{order}/info-requests', null, self::READ_ANY_USER],

        '_api_/order_info_messages/{id}{._format}_get' => ['GET', '/api/v1/order_info_messages/{infoMessage}', null, [401, 200, 200, 200, 404, 200]],
        '_api_/order_info_messages{._format}_get_collection' => ['GET', '/api/v1/order_info_messages', null, self::READ_ANY_USER],
        // The agent cannot even reference the information request of another company (400).
        '_api_/order_info_messages{._format}_post' => ['POST', '/api/v1/order_info_messages', 'infoMessage', [401, 201, 201, 403, 400, 201]],
        '_api_/order_info_messages/{id}{._format}_delete' => ['DELETE', '/api/v1/order_info_messages/{+infoMessage}', null, [401, 403, 403, 403, 404, 204]],
        '_api_/order-info-requests/{infoRequestId}/messages_get_collection' => ['GET', '/api/v1/order-info-requests/{infoRequest}/messages', null, self::READ_ANY_USER],
        '_api_/order-info-requests/{infoRequestId}/messages_post' => ['POST', '/api/v1/order-info-requests/{+infoRequest}/messages', 'infoMessage', [401, 201, 201, 403, 400, 201]],

        '_api_/tracking_events{._format}_get_collection' => ['GET', '/api/v1/tracking_events', null, self::READ_ANY_USER],
        '_api_/tracking_events/{id}{._format}_get' => ['GET', '/api/v1/tracking_events/{trackingEvent}', null, [401, 200, 200, 200, 404, 200]],
        '_api_/tracking_events{._format}_post' => ['POST', '/api/v1/tracking_events', 'trackingEvent', self::CREATE_ADMIN],
        '_api_/tracking_events/{id}{._format}_delete' => ['DELETE', '/api/v1/tracking_events/{+trackingEvent}', null, [401, 403, 403, 403, 404, 204]],

        // --- support tickets -----------------------------------------------------------
        '_api_/support_tickets/{id}{._format}_get' => ['GET', '/api/v1/support_tickets/{ticket}', null, [401, 200, 200, 200, 404, 200]],
        '_api_/support_tickets{._format}_get_collection' => ['GET', '/api/v1/support_tickets', null, self::READ_ANY_USER],
        '_api_/support_tickets{._format}_post' => ['POST', '/api/v1/support_tickets', 'form:ticket', [401, 201, 201, 403, 403, 201]],
        '_api_/support_tickets/{id}{._format}_patch' => ['PATCH', '/api/v1/support_tickets/{ticket}', ['status' => 'open'], [401, 200, 200, 403, 403, 200]],

        // --- users and invitations -----------------------------------------------------
        '_api_/users{._format}_get_collection' => ['GET', '/api/v1/users', null, [401, 200, 200, 403, 200, 200]],
        '_api_/users{._format}_post' => ['POST', '/api/v1/users', 'user', [401, 403, 201, 403, 403, 201]],
        // {user} is a colleague of the client-A actors; reading yourself is the next row.
        '_api_/users/{id}{._format}_get' => ['GET', '/api/v1/users/{user}', null, [401, 403, 200, 403, 404, 200]],
        '_api_/users/{id}{._format}_get | self' => ['GET', '/api/v1/users/{self}', null, [401, 200, 200, 200, 200, 200]],
        '_api_/users/{id}{._format}_put' => ['PUT', '/api/v1/users/{+user}', 'user', [401, 403, 200, 403, 404, 200]],
        '_api_/users/{id}{._format}_patch' => ['PATCH', '/api/v1/users/{user}', ['phoneNumber' => '+43 1 000'], [401, 403, 200, 403, 404, 200]],
        '_api_/users/{id}{._format}_patch | self' => ['PATCH', '/api/v1/users/{self}', ['phoneNumber' => '+43 1 000'], [401, 200, 200, 200, 200, 200]],
        '_api_/users/{id}{._format}_delete' => ['DELETE', '/api/v1/users/{+user}', null, [401, 403, 204, 403, 404, 204]],
        'users_export_excel' => ['GET', '/api/users/export/excel', null, self::READ_ADMIN],
        'admin_request_password_reset' => ['POST', '/api/admin/users/{+user}/request-password-reset', null, self::UPDATE_ADMIN],
        'admin_get_password_reset_history' => ['GET', '/api/admin/users/{user}/password-reset-history', null, self::READ_ADMIN],

        '_api_/user_invitations{._format}_get_collection' => ['GET', '/api/v1/user_invitations', null, [401, 403, 200, 403, 403, 200]],
        '_api_/user_invitations{._format}_post' => ['POST', '/api/v1/user_invitations', 'invitation', [401, 403, 201, 403, 403, 201]],
        '_api_/user_invitations/{id}{._format}_get' => ['GET', '/api/v1/user_invitations/{invitation}', null, [401, 403, 200, 403, 404, 200]],
        '_api_/user_invitations/{id}{._format}_delete' => ['DELETE', '/api/v1/user_invitations/{+invitation}', null, [401, 403, 204, 403, 403, 204]],

        // --- dashboard and profile -----------------------------------------------------
        '_api_/dashboard/performance_get' => ['GET', '/api/v1/dashboard/performance', null, self::READ_ANY_USER],
        'api_dashboard_performance_overview' => ['GET', '/api/dashboard/performance-overview', null, self::READ_ANY_USER],
        'api_dashboard_order_status_distribution' => ['GET', '/api/v1/dashboard/order-status-distribution', null, self::READ_ANY_USER],
        'api_me' => ['GET', '/api/me', null, self::READ_ANY_USER],
        'api_logout' => ['POST', '/api/logout', [], self::READ_ANY_USER],

        // --- public authentication endpoints: credentials make no difference -----------
        // Unknown account, so no mail is sent; the answer never tells.
        'forgot_password' => ['POST', '/api/auth/forgot-password', 'forgotPassword', self::PUBLIC_200],
        'validate_reset_token' => ['GET', '/api/auth/validate-reset-token/matrix-unknown-token', null, self::PUBLIC_200],
        'reset_password' => ['POST', '/api/auth/reset-password', ['token' => 'matrix-unknown-token', 'newPassword' => 'Matrix-Pass-1'], self::PUBLIC_400],
        'user_invitation_verify' => ['GET', '/api/user_invitations/verify/{invitationToken}', null, self::PUBLIC_200],
        'user_invitation_complete' => ['POST', '/api/user_invitations/complete', ['token' => 'matrix-unknown-token', 'password' => 'Matrix-Pass-1'], self::PUBLIC_400],
        // Wrong credentials and a missing refresh token: reached by everyone, accepted for no one.
        'api_login_check' => ['POST', '/api/login_check', 'login', self::PUBLIC_401],
        'gesdinet_jwt_refresh_token' => ['POST', '/api/token/refresh', ['refresh_token' => 'matrix-unknown-token'], self::PUBLIC_401],

        // --- API description -----------------------------------------------------------
        'api_doc' => ['GET', '/api/v1/docs.jsonld', null, self::PUBLIC_200],
        'api_entrypoint' => ['GET', '/api/v1/index', null, self::READ_ANY_USER],
        'api_jsonld_context' => ['GET', '/api/v1/contexts/Product', null, self::READ_ANY_USER],
    ];

    /**
     * Cells where the application answers differently from the expectation above.
     * The expectation stays; the cell is reported as incomplete until it is fixed.
     * row => [actor => reason].
     */
    private const KNOWN_DEFECTS = [
        // Every PUT operation fails for the callers that are allowed to use it.
        '_api_/addresses/{id}{._format}_put' => self::PUT_OWNER,
        '_api_/clients/{id}{._format}_put' => self::PUT_ADMIN,
        '_api_/client_product_prices/{id}{._format}_put' => self::PUT_ADMIN,
        '_api_/countries/{id}{._format}_put' => self::PUT_ADMIN,
        '_api_/delivery_prices/{id}{._format}_put' => self::PUT_ADMIN,
        '_api_/delivery_types/{id}{._format}_put' => self::PUT_ADMIN,
        '_api_/discounts/{id}{._format}_put' => self::PUT_ADMIN,
        '_api_/fuel_surcharges/{id}{._format}_put' => self::PUT_ADMIN,
        '_api_/import_manuals/{id}{._format}_put' => self::PUT_ADMIN,
        '_api_/import_manual_statuses/{id}{._format}_put' => self::PUT_ADMIN,
        '_api_/import_manual_types/{id}{._format}_put' => self::PUT_ADMIN,
        '_api_/packaging_prices/{id}{._format}_put' => self::PUT_ADMIN,
        '_api_/payment_types/{id}{._format}_put' => self::PUT_ADMIN,
        '_api_/tax_types/{id}{._format}_put' => self::PUT_ADMIN,
        '_api_/warehouses/{id}{._format}_put' => self::PUT_ADMIN,
        '_api_/products/{id}{._format}_put' => self::PUT_ADMIN,
        '_api_/product_discounts/{id}{._format}_put' => self::PUT_ADMIN,
        '_api_/product_groups/{id}{._format}_put' => self::PUT_ADMIN,
        '_api_/product_product_links/{id}{._format}_put' => self::PUT_ADMIN,
        '_api_/documentations/{id}{._format}_put' => self::PUT_ADMIN,
        '_api_/orders/{id}{._format}_put' => self::PUT_OWNER,
        '_api_/users/{id}{._format}_put' => ['clientAdmin' => self::PUT_BROKEN, 'admin' => self::PUT_BROKEN],

        'clients_export_excel' => ['admin' => 'The client export answers 500: ClientExcelController calls Client::getIsLegalEntity(), which does not exist.'],
        'api_documentation_categories' => [
            'client' => self::CATEGORIES_SHADOWED,
            'clientAdmin' => self::CATEGORIES_SHADOWED,
            'finance' => self::CATEGORIES_SHADOWED,
            'agent' => self::CATEGORIES_SHADOWED,
            'admin' => self::CATEGORIES_SHADOWED,
        ],
        '_api_/media_items{._format}_post' => [
            'client' => self::UPLOAD_OPEN,
            'clientAdmin' => self::UPLOAD_OPEN,
            'finance' => self::UPLOAD_OPEN,
            'agent' => self::UPLOAD_OPEN,
        ],
        'order_checkout' => ['finance' => 'A finance user can place an order through /orders/checkout: the security expression of the operation is not applied to its controller.'],
        '_api_/order_info_requests{._format}_post' => ['admin' => 'Creating an information request answers 500: nothing sets createdBy (NOT NULL).'],
        '_api_/order_info_requests/{id}{._format}_patch' => ['finance' => 'A finance user (notification-only role) can change an information request.'],
        '_api_/order_info_messages{._format}_post' => [
            'client' => self::MESSAGE_BROKEN,
            'clientAdmin' => self::MESSAGE_BROKEN,
            'finance' => self::MESSAGE_BROKEN,
            'admin' => self::MESSAGE_BROKEN,
        ],
        '_api_/order-info-requests/{infoRequestId}/messages_post' => [
            'client' => self::MESSAGE_BROKEN,
            'clientAdmin' => self::MESSAGE_BROKEN,
            'finance' => self::MESSAGE_BROKEN,
            'admin' => self::MESSAGE_BROKEN,
        ],
        '_api_/tracking_events{._format}_post' => ['admin' => 'Creating a tracking event answers 422 for every status: the Choice constraint compares the string with TrackingStatus enum cases.'],
    ];

    private const PUT_BROKEN = 'PUT answers 500: the replacing entity has no createdAt (NOT NULL column, typed property).';
    private const PUT_ADMIN = ['admin' => self::PUT_BROKEN];
    private const PUT_OWNER = ['client' => self::PUT_BROKEN, 'clientAdmin' => self::PUT_BROKEN, 'admin' => self::PUT_BROKEN];
    private const CATEGORIES_SHADOWED = '/documentations/categories is shadowed by /documentations/{id} and always answers 404.';
    private const UPLOAD_OPEN = 'POST /media_items.jsonld reaches the upload action for non-admins: access_control does not match the suffix and the security expression of the operation is not applied to its controller.';
    private const MESSAGE_BROKEN = 'Posting an information message answers 500 for every caller: nothing sets the sender (NOT NULL).';

    /** Routes under /api that carry no business operation (error and schema plumbing of API Platform). */
    private const FRAMEWORK_ROUTES = [
        'api_genid',
        'api_validation_errors',
        '_api_errors',
        '_api_validation_errors_problem',
        '_api_validation_errors_hydra',
        '_api_validation_errors_jsonapi',
        '_api_validation_errors_xml',
    ];

    /** IRI collection segment => table, for rows created through the API. */
    private const TABLES = [
        'addresses' => 'address',
        'clients' => 'client',
        'client_product_prices' => 'client_product_price',
        'countries' => 'country',
        'delivery_prices' => 'delivery_price',
        'delivery_types' => 'delivery_type',
        'discounts' => 'discount',
        'documentations' => 'documentation',
        'fuel_surcharges' => 'fuel_surcharge',
        'import_manuals' => 'import_manual_entity',
        'import_manual_statuses' => 'import_manual_status_entity',
        'import_manual_types' => 'import_manual_type_entity',
        'media_items' => 'media_item',
        'orders' => 'order',
        'order_info_messages' => 'order_info_message',
        'order_info_requests' => 'order_info_request',
        'packaging_prices' => 'packaging_price',
        'payment_types' => 'payment_type',
        'products' => 'product',
        'product_discounts' => 'product_discount',
        'product_groups' => 'product_group',
        'product_product_links' => 'product_product_link',
        'support_tickets' => 'support_ticket',
        'tax_types' => 'tax_type',
        'tracking_events' => 'tracking_event',
        'users' => 'user',
        'user_invitations' => 'user_invitation',
        'warehouses' => 'warehouse',
    ];

    private static ?string $suffix = null;
    /** @var array<string,int|string> shared fixtures: name => id (support tickets have a GUID) */
    private static array $world = [];
    /** @var list<array{string,int|string}> rows of the shared fixtures, in creation order */
    private static array $worldRows = [];
    /** @var array<string,string> actor => JWT */
    private static array $tokens = [];
    private static ?string $invitationToken = null;

    private KernelBrowser $client;
    private EntityManagerInterface $em;
    /** @var list<array{string,int|string}> rows created by the current test */
    private array $rows = [];
    private bool $shared = false;
    private string $lastBody = '';
    private int $sequence = 0;

    protected function setUp(): void
    {
        self::ensureKernelShutdown();
        $this->client = static::createClient();
        $this->client->disableReboot();
        $this->em = self::getContainer()->get(EntityManagerInterface::class);
        self::$suffix ??= bin2hex(random_bytes(4));
        $this->rows = [];
    }

    protected function tearDown(): void
    {
        try {
            if (isset($this->em)) {
                // The connection outlives an EntityManager closed by a failed request.
                $conn = $this->em->getConnection();
                // Orders placed by the actors during the test (POST, checkout).
                $keep = array_filter([self::$world['order'] ?? null, self::$world['draft'] ?? null]);
                foreach ($this->actorOrderIds($conn) as $orderId) {
                    if (!in_array($orderId, $keep, true)) {
                        self::deleteRow($conn, 'order', $orderId);
                    }
                }
                self::deleteRows($conn, $this->rows);
                self::deleteMessages($conn);
            }
        } finally {
            parent::tearDown();
        }
    }

    public static function tearDownAfterClass(): void
    {
        if (self::$suffix === null) {
            return;
        }
        try {
            self::ensureKernelShutdown();
            $conn = self::bootKernel()->getContainer()->get('doctrine')->getConnection();
            $users = "SELECT id FROM user WHERE email LIKE 'am-%-" . self::$suffix . "@example.test'";
            $clients = "SELECT id FROM client WHERE code LIKE 'AM-%-" . self::$suffix . "'";

            foreach ($conn->fetchFirstColumn("SELECT id FROM `order` WHERE user_id IN ($users)") as $orderId) {
                self::deleteRow($conn, 'order', (int) $orderId);
            }
            $conn->executeStatement("DELETE FROM support_ticket WHERE user_id IN ($users)");
            self::deleteRows($conn, self::$worldRows);
            $conn->executeStatement("DELETE FROM password_reset_token WHERE user_id IN ($users) OR created_by_id IN ($users)");
            $conn->executeStatement("DELETE FROM user_invitation WHERE client_id IN ($clients) OR email LIKE 'am-%-" . self::$suffix . "@example.test'");
            $conn->executeStatement("DELETE FROM address WHERE client_id IN ($clients)");
            $conn->executeStatement("DELETE FROM client_product_price WHERE client_id IN ($clients)");
            $conn->executeStatement("DELETE FROM user WHERE email LIKE 'am-%-" . self::$suffix . "@example.test'");
            $conn->executeStatement("DELETE FROM client WHERE code LIKE 'AM-%-" . self::$suffix . "'");
            self::deleteMessages($conn);
        } finally {
            self::$world = [];
            self::$worldRows = [];
            self::$tokens = [];
            self::$invitationToken = null;
            self::$suffix = null;
            self::ensureKernelShutdown();
        }
    }

    // --- the tests --------------------------------------------------------------------

    /** @return iterable<string, array{string}> */
    public static function rows(): iterable
    {
        foreach (array_keys(self::MATRIX) as $row) {
            yield $row => [$row];
        }
    }

    #[DataProvider('rows')]
    public function testOperationAnswersEveryActorAsTheMatrixSays(string $row): void
    {
        [$method, $url, $body, $expected] = self::MATRIX[$row];
        $routeName = self::routeOf($row);
        $route = self::getContainer()->get(RouterInterface::class)->getRouteCollection()->get($routeName);
        self::assertNotNull($route, sprintf('The matrix names route "%s", which the router does not know.', $routeName));

        $this->resetApiLimiter();

        $formats = [''];
        if ($method !== 'GET' && str_contains($route->getPath(), '{_format}')) {
            $formats[] = '.jsonld';
        }

        $mismatches = [];
        $defects = [];
        foreach ($formats as $format) {
            foreach (self::ACTORS as $i => $actor) {
                $status = $this->call($actor, $method, $url, $body, $format);
                $matches = $expected[$i] === self::OK
                    ? !in_array($status, [401, 403], true)
                    : $status === $expected[$i];

                if ($matches) {
                    continue;
                }
                if (isset(self::KNOWN_DEFECTS[$row][$actor])) {
                    $defects[$actor] = self::KNOWN_DEFECTS[$row][$actor];
                } else {
                    $mismatches[] = sprintf(
                        '%s %s%s as %s: expected %s, got %d (%s)',
                        $method,
                        $url,
                        $format,
                        $actor,
                        $expected[$i],
                        $status,
                        mb_substr($this->lastBody, 0, 300)
                    );
                }
            }
        }

        self::assertSame([], $mismatches, "\n" . implode("\n", $mismatches));
        self::assertSame(
            [],
            array_keys(array_diff_key(self::KNOWN_DEFECTS[$row] ?? [], $defects)),
            $row . ': these actors now get the expected answer, remove them from KNOWN_DEFECTS.'
        );

        if ($defects !== []) {
            self::markTestIncomplete(implode(' ', array_unique($defects)));
        }
    }

    public function testEveryApiRouteHasAMatrixRow(): void
    {
        $routes = [];
        foreach (self::getContainer()->get(RouterInterface::class)->getRouteCollection() as $name => $route) {
            if (str_starts_with($route->getPath(), '/api')) {
                $routes[$name] = $route;
            }
        }

        $covered = array_unique(array_map(self::routeOf(...), array_keys(self::MATRIX)));
        $known = array_merge($covered, self::FRAMEWORK_ROUTES);

        self::assertSame([], array_values(array_diff(array_keys($routes), $known)), 'Routes without a row in the authorization matrix.');
        self::assertSame([], array_values(array_diff($known, array_keys($routes))), 'Matrix rows (or framework routes) for routes that no longer exist.');

        // Each row really exercises the route it names: same method, same path shape.
        foreach (self::MATRIX as $row => [$method, $url]) {
            $route = $routes[self::routeOf($row)];
            self::assertTrue(
                $route->getMethods() === [] || in_array($method, $route->getMethods(), true),
                sprintf('%s: the route does not accept %s.', $row, $method)
            );
            self::assertMatchesRegularExpression(self::pathPattern($route->getPath()), strtok($url, '?'), $row);
        }
    }

    /**
     * The matrix sends the media upload without a file. This sends a real one, to
     * show what the missing access check on the ".jsonld" form of the route means.
     */
    public function testFormatSuffixDoesNotOpenTheMediaUploadToNonAdmins(): void
    {
        $this->resetApiLimiter();
        $uploadDirectory = self::getContainer()->getParameter('media_directory');
        $stored = [];

        try {
            foreach (['client', 'finance', 'agent'] as $actor) {
                $path = tempnam(sys_get_temp_dir(), 'am');
                file_put_contents($path, 'authorization matrix ' . self::$suffix);
                $file = new UploadedFile($path, 'am-' . self::$suffix . '.txt', 'text/plain', null, true);

                $this->em->clear();
                $this->client->request('POST', '/api/v1/media_items.jsonld', [], ['file' => $file], [
                    'HTTP_AUTHORIZATION' => 'Bearer ' . $this->tokenFor($actor),
                    'HTTP_ACCEPT' => 'application/ld+json',
                    'CONTENT_TYPE' => 'multipart/form-data',
                ]);
                $response = $this->client->getResponse();
                @unlink($path);

                if ($response->getStatusCode() === 201) {
                    $created = json_decode((string) $response->getContent(), true);
                    $this->rows[] = ['media_item', (int) $created['id']];
                    @unlink($uploadDirectory . '/' . basename((string) $created['filePath']));
                    $stored[] = $actor;
                    continue;
                }
                self::assertSame(403, $response->getStatusCode(), $actor . ': ' . $response->getContent());
            }
        } finally {
            // Nothing this run uploaded may stay in the public upload directory.
            foreach (glob($uploadDirectory . '/am-' . self::$suffix . '-*') ?: [] as $leftover) {
                @unlink($leftover);
            }
        }

        if ($stored !== []) {
            self::markTestIncomplete(sprintf('A file uploaded as %s was stored. %s', implode(', ', $stored), self::UPLOAD_OPEN));
        }
    }

    public function testEveryRowHasOneExpectationPerActor(): void
    {
        foreach (self::MATRIX as $row => $definition) {
            self::assertCount(4, $definition, $row);
            self::assertCount(count(self::ACTORS), $definition[3], $row);
            // Nothing is open to a caller without credentials unless the row says "public".
            if ($definition[3][0] !== 401) {
                self::assertCount(1, array_unique($definition[3]), $row . ': an endpoint open to anonymous callers answers everyone alike.');
            }
        }
        foreach (self::KNOWN_DEFECTS as $row => $cells) {
            self::assertArrayHasKey($row, self::MATRIX);
            self::assertSame([], array_diff(array_keys($cells), self::ACTORS), $row);
        }
    }

    // --- requests ---------------------------------------------------------------------

    private function call(string $actor, string $method, string $url, mixed $body, string $format): int
    {
        // Entities a previous request left in the shared EntityManager must not leak,
        // and a request that ended in a database error leaves it closed.
        if (!$this->em->isOpen()) {
            self::getContainer()->get('doctrine')->resetManager();
            $this->em = self::getContainer()->get(EntityManagerInterface::class);
        }
        $this->em->clear();
        $this->client->getCookieJar()->clear();

        $url = $this->resolveUrl($url, $actor);
        if ($format !== '') {
            [$path, $query] = array_pad(explode('?', $url, 2), 2, null);
            $url = $path . $format . ($query !== null ? '?' . $query : '');
        }

        // A fresh address per request keeps the per-IP limiters out of the picture.
        $server = [
            'REMOTE_ADDR' => sprintf('10.%d.%d.%d', random_int(1, 254), random_int(1, 254), random_int(1, 254)),
            'HTTP_ACCEPT' => 'application/ld+json',
        ];
        if ($actor !== 'anonymous') {
            $server['HTTP_AUTHORIZATION'] = 'Bearer ' . $this->tokenFor($actor);
        }

        $parameters = [];
        $content = null;
        if (is_string($body) && str_starts_with($body, 'form:')) {
            $parameters = $this->payload(substr($body, 5), $actor);
            $server['CONTENT_TYPE'] = 'multipart/form-data';
        } elseif ($body !== null) {
            $payload = is_string($body) ? $this->payload($body, $actor) : $body;
            $server['CONTENT_TYPE'] = $method === 'PATCH' ? 'application/merge-patch+json' : 'application/ld+json';
            $content = json_encode((object) $payload, JSON_THROW_ON_ERROR);
        }

        try {
            $this->client->request($method, $url, $parameters, [], $server, $content);
        } catch (\Throwable $e) {
            // A PHP error the kernel does not turn into a response is a 500 in production.
            $this->lastBody = $e::class . ': ' . $e->getMessage();

            return 500;
        }
        $response = $this->client->getResponse();
        $this->lastBody = (string) $response->getContent();

        // Remember what a successful write created, so tearDown removes it.
        if ($method === 'POST' && $response->getStatusCode() === 201) {
            $decoded = json_decode($response->getContent() ?: 'null', true);
            if (is_array($decoded) && preg_match('#^/api/v1/([a-z_]+)/([\w-]+)$#', (string) ($decoded['@id'] ?? ''), $m) && isset(self::TABLES[$m[1]])) {
                $this->rows[] = [self::TABLES[$m[1]], $m[2]];
            }
        }

        return $response->getStatusCode();
    }

    private function resolveUrl(string $url, string $actor): string
    {
        return preg_replace_callback('/\{(\+?)(\w+)\}/', function (array $m) use ($actor): string {
            if ($m[2] === 'self') {
                return (string) $this->fixture($actor === 'anonymous' ? 'client' : $actor);
            }
            if ($m[2] === 'invitationToken') {
                $this->fixture('invitation');

                return (string) self::$invitationToken;
            }

            return (string) ($m[1] === '+' ? $this->create($m[2]) : $this->fixture($m[2]));
        }, $url);
    }

    private function tokenFor(string $actor): string
    {
        return self::$tokens[$actor] ??= self::getContainer()->get(JWTTokenManagerInterface::class)
            ->create($this->em->find(User::class, $this->fixture($actor)));
    }

    /** The baseline API limiter counts per user; the actors start every test with a full budget. */
    private function resetApiLimiter(): void
    {
        $limiter = self::getContainer()->get('limiter.api');
        foreach (array_slice(self::ACTORS, 1) as $actor) {
            $limiter->create('api_user_' . self::email($actor))->reset();
        }
    }

    // --- payloads ---------------------------------------------------------------------

    /** @return array<string,mixed> */
    private function payload(string $name, string $actor): array
    {
        $tag = $this->tag();
        $isAdmin = $actor === 'admin';

        return match ($name) {
            'named' => ['name' => 'AM ' . $tag],
            'address' => ['street' => 'AM street ' . $tag, 'city' => 'Vienna', 'isDelivery' => true]
                + ($isAdmin ? ['client' => $this->iri('clients', 'clientA')] : []),
            'client' => ['name' => 'AM client ' . $tag, 'code' => 'AM-P' . $this->sequence . '-' . self::$suffix],
            'clientProductPrice' => [
                'client' => $this->iri('clients', 'clientA'),
                'product' => '/api/v1/products/' . $this->create('product'),
                'price' => 5.5,
            ],
            'country' => ['name' => 'AM country ' . $tag, 'code' => $this->freeCountryCode(), 'taxType' => $this->iri('tax_types', 'taxType')],
            'deliveryPrice' => ['name' => 'AM ' . $tag, 'priceBase' => '1.00', 'deliveryType' => $this->iri('delivery_types', 'deliveryType')],
            'discount' => ['name' => 'AM ' . $tag, 'adjustmentPercent' => '-5.00', 'clients' => [$this->iri('clients', 'clientA')]],
            'importManual' => ['filename' => 'am-' . $tag . '.csv'],
            'packagingPrice' => ['name' => 'AM ' . $tag, 'priceBase' => '1.00'],
            'taxType' => ['name' => 'AM ' . $tag, 'percent' => '20.00'],
            'product' => ['name' => 'AM product ' . $tag, 'slug' => 'am-product-' . $tag, 'partNo' => 'AM-' . $tag, 'price' => 12.5],
            'productDiscount' => ['productId' => $this->fixture('product'), 'discountId' => $this->fixture('discount')],
            'productLink' => [
                'parentProductId' => $this->fixture('product'),
                'childProductId' => $this->create('product'),
                'relationType' => 'alternative',
            ],
            'documentation' => ['title' => 'AM documentation ' . $tag, 'slug' => 'am-documentation-' . $tag, 'content' => 'Matrix.'],
            // The agent orders for the client it manages, everyone else for themselves.
            'order' => ['isDraft' => true, 'items' => [['product' => $this->iri('products', 'product'), 'quantity' => 1]
                + ($actor === 'agent' ? ['onBehalfOfClient' => $this->iri('clients', 'clientA')] : [])]]
                + ($actor === 'agent' ? ['onBehalfOfClient' => $this->iri('clients', 'clientA')] : []),
            'checkout' => ['groups' => [[
                // Agents and admins have no company of their own to order for.
                'onBehalfOfClient' => in_array($actor, ['agent', 'admin'], true) ? $this->iri('clients', 'clientA') : null,
                'shippingAddressId' => $this->create('address'),
                'billingAddressId' => null,
                'items' => [['product' => $this->iri('products', 'product'), 'quantity' => 1]],
            ]]],
            'infoRequest' => ['order' => $this->iri('orders', 'order'), 'orderItem' => $this->iri('order_items', 'orderItem')],
            'infoMessage' => ['infoRequest' => $this->iri('order_info_requests', 'infoRequest'), 'messageText' => 'AM ' . $tag],
            'trackingEvent' => ['orderRef' => $this->iri('orders', 'order'), 'status' => 'in_transit', 'occurredAt' => '2026-01-05T10:00:00+00:00'],
            'ticket' => ['subject' => 'AM ticket ' . $tag, 'message' => 'Raised by the authorization matrix.', 'urgency' => 'low'],
            'user' => [
                'email' => 'am-api' . $tag . '@example.test',
                'plainPassword' => 'Matrix-Pass-1',
                'firstName' => 'Matrix',
                'lastName' => 'User',
                'roles' => ['ROLE_CLIENT'],
                'client' => $this->iri('clients', 'clientA'),
            ],
            'invitation' => [
                'email' => 'am-inv' . $tag . '@example.test',
                'firstName' => 'Matrix',
                'lastName' => 'Invitee',
                'roles' => ['ROLE_CLIENT'],
            ] + ($isAdmin ? ['client' => $this->iri('clients', 'clientA')] : []),
            'forgotPassword' => ['email' => 'am-nobody' . $tag . '@example.test'],
            'login' => ['username' => 'am-nobody' . $tag . '@example.test', 'password' => 'Wrong-Password-1'],
        };
    }

    /** A value that is unique per request and carries the run suffix: "-<n>-<suffix>". */
    private function tag(): string
    {
        return '-' . ++$this->sequence . bin2hex(random_bytes(2)) . '-' . self::$suffix;
    }

    private function iri(string $collection, string $fixture): string
    {
        return '/api/v1/' . $collection . '/' . $this->fixture($fixture);
    }

    private function freeCountryCode(): string
    {
        $conn = $this->em->getConnection();
        do {
            $code = chr(random_int(65, 90)) . chr(random_int(65, 90));
        } while ($conn->fetchOne('SELECT 1 FROM country WHERE code = ?', [$code]) !== false);

        return $code;
    }

    // --- fixtures ---------------------------------------------------------------------

    /** Id of a shared fixture, created on first use and kept for the whole class. */
    private function fixture(string $name): int|string
    {
        if (!isset(self::$world[$name])) {
            $outer = $this->shared;
            $this->shared = true;
            try {
                self::$world[$name] = $this->create($name);
            } finally {
                $this->shared = $outer;
            }
        }

        return self::$world[$name];
    }

    private function ref(string $class, string $fixture): object
    {
        return $this->em->getReference($class, $this->fixture($fixture));
    }

    private static function email(string $tag): string
    {
        return 'am-' . strtolower($tag) . '-' . self::$suffix . '@example.test';
    }

    /** Creates one fixture row and returns its id. */
    private function create(string $name): int|string
    {
        $tag = $this->tag();
        [$table, $entity] = match ($name) {
            'clientA' => ['client', (new Client())->setName('AM client A ' . self::$suffix)->setCode('AM-A-' . self::$suffix)],
            'agency' => ['client', (new Client())->setName('AM agency ' . self::$suffix)->setCode('AM-G-' . self::$suffix)
                ->setIsClientAgent(true)->addManagedClient($this->ref(Client::class, 'clientA'))],
            'newClient' => ['client', (new Client())->setName('AM client' . $tag)->setCode('AM-N' . $this->sequence . bin2hex(random_bytes(2)) . '-' . self::$suffix)],
            'client' => ['user', $this->user('client', ['ROLE_CLIENT'], 'clientA')],
            'clientAdmin' => ['user', $this->user('clientAdmin', ['ROLE_CLIENT_ADMIN'], 'clientA')],
            'finance' => ['user', $this->user('finance', ['ROLE_FINANCE'], 'clientA')],
            'agent' => ['user', $this->user('agent', ['ROLE_USER_CLIENT_AGENT'], 'agency')],
            'admin' => ['user', $this->user('admin', ['ROLE_ADMIN'], null)],
            'user' => ['user', $this->user('colleague' . $tag, ['ROLE_CLIENT'], 'clientA')],
            'address' => ['address', (new Address())->setClient($this->ref(Client::class, 'clientA'))
                ->setStreet('AM street' . $tag)->setCity('Vienna')->setIsDelivery(true)],
            'product' => ['product', (new Product())->setName('AM product' . $tag)->setSlug('am-product' . $tag)
                ->setPartNo('AM' . $tag)->setPrice(10.0)],
            'clientProductPrice' => ['client_product_price', (new ClientProductPrice())
                ->setClient($this->ref(Client::class, 'clientA'))
                ->setProduct($this->em->getReference(Product::class, $this->create('product')))->setPrice(5.0)],
            'country' => ['country', (new Country())->setName('AM country' . $tag)->setCode($this->freeCountryCode())
                ->setTaxType($this->ref(TaxType::class, 'taxType'))],
            'taxType' => ['tax_type', (new TaxType())->setName('AM' . $tag)->setPercent('20.00')],
            'warehouse' => ['warehouse', (new Warehouse())->setName('AM' . $tag)],
            'deliveryType' => ['delivery_type', (new DeliveryType())->setName('AM' . $tag)],
            'deliveryPrice' => ['delivery_price', (new DeliveryPrice())->setName('AM' . $tag)->setPriceBase('1.00')
                ->setDeliveryType($this->ref(DeliveryType::class, 'deliveryType'))],
            'discount' => ['discount', (new Discount())->setName('AM' . $tag)->setAdjustmentPercent('-5.00')
                ->addClient($this->ref(Client::class, 'clientA'))],
            'fuelSurcharge' => ['fuel_surcharge', (new FuelSurcharge())->setName('AM' . $tag)],
            'importManual' => ['import_manual_entity', (new ImportManual())->setFilename('am' . $tag . '.csv')],
            'importManualStatus' => ['import_manual_status_entity', (new ImportManualStatus())->setName('AM' . $tag)],
            'importManualType' => ['import_manual_type_entity', (new ImportManualType())->setName('AM' . $tag)],
            'packagingPrice' => ['packaging_price', (new PackagingPrice())->setName('AM' . $tag)->setPriceBase('1.00')],
            'paymentType' => ['payment_type', (new PaymentType())->setName('AM' . $tag)],
            'productDiscount' => ['product_discount', (new ProductDiscount())
                ->setProductId($this->fixture('product'))->setDiscountId($this->fixture('discount'))],
            'productGroup' => ['product_group', (new ProductGroup())->setName('AM' . $tag)->setSlug('am-group' . $tag)],
            'productLink' => ['product_product_link', (new ProductProductLink())
                ->setParentProductId($this->fixture('product'))->setChildProductId($this->create('product'))
                ->setRelationType(ProductLinkRelationType::Alternative)],
            'documentation' => ['documentation', (new Documentation())->setTitle('AM documentation' . $tag)
                ->setSlug('am-documentation' . $tag)->setContent('Matrix.')],
            'revision' => ['documentation_revision', (new DocumentationRevision())
                ->setDocumentation($this->ref(Documentation::class, 'documentation'))
                ->setTitle('AM revision' . $tag)->setContent('Earlier.')->setRevisionNumber(1)],
            'documentationMedia' => ['media_item', (new MediaItem())->setFilename('am' . $tag . '.jpg')
                ->setFilePath('/uploads/am' . $tag . '.jpg')->setDocumentation($this->ref(Documentation::class, 'documentation'))],
            'mediaItem' => ['media_item', (new MediaItem())->setFilename('am' . $tag . '.jpg')->setFilePath('/uploads/am' . $tag . '.jpg')],
            'order' => ['order', $this->order(false)],
            'draft' => ['order', $this->order(true)],
            'orderItem' => ['order_item', null],
            'orderLog' => ['order_log', (new OrderLog())->setOrder($this->ref(Order::class, 'order'))
                ->setPreviousStatus(Order::STATUS_DRAFT)->setNewStatus(Order::STATUS_NEW)],
            'infoRequest' => ['order_info_request', (new OrderInfoRequest())->setOrder($this->ref(Order::class, 'order'))
                ->setOrderItem($this->ref(OrderItem::class, 'orderItem'))->setCreatedBy($this->ref(User::class, 'admin'))],
            'infoMessage' => ['order_info_message', (new OrderInfoMessage())
                ->setInfoRequest($this->ref(OrderInfoRequest::class, 'infoRequest'))
                ->setSender($this->ref(User::class, 'admin'))->setMessageText('AM message' . $tag)],
            'trackingEvent' => ['tracking_event', (new TrackingEvent())->setOrderRef($this->ref(Order::class, 'order'))
                ->setStatus('in_transit')->setOccurredAt(new \DateTime('-1 day'))],
            'ticket' => ['support_ticket', (new SupportTicket())->setSubject('AM ticket' . $tag)->setMessage('Raised by the authorization matrix.')
                ->setUser($this->ref(User::class, 'client'))],
            'invitation' => ['user_invitation', $this->invitation($tag)],
        };

        if ($name === 'orderItem') {
            // The single line of the shared order.
            return (int) $this->em->getConnection()->fetchOne('SELECT id FROM order_item WHERE order_ref_id = ?', [$this->fixture('order')]);
        }

        $this->em->persist($entity);
        $this->em->flush();
        $id = $entity->getId();

        if ($this->shared) {
            self::$worldRows[] = [$table, $id];
        } else {
            $this->rows[] = [$table, $id];
        }
        if ($name === 'invitation' && $this->shared) {
            self::$invitationToken = $entity->getToken();
        }

        return $id;
    }

    /** @param string[] $roles */
    private function user(string $tag, array $roles, ?string $clientFixture): User
    {
        $user = (new User())->setEmail(self::email($tag))->setFirstName('Matrix')->setLastName(ucfirst($tag));
        $user->setPassword('not-used-in-tests');
        $user->setRoles($roles);
        $user->setClient($clientFixture !== null ? $this->ref(Client::class, $clientFixture) : null);

        return $user;
    }

    /** An order with one line, placed by the client actor. */
    private function order(bool $draft): Order
    {
        $item = (new OrderItem())->setProduct($this->ref(Product::class, 'product'))
            ->setQuantity(1)->setUnitPrice(10.0)->setSubtotal(10.0);
        $order = (new Order())->setUser($this->ref(User::class, 'client'))
            ->setIsDraft($draft)->setStatus($draft ? Order::STATUS_DRAFT : Order::STATUS_NEW)
            ->setTotalAmount(10.0)->setSubtotalBeforeDiscount(10.0);
        $order->addItem($item);

        return $order;
    }

    private function invitation(string $tag): UserInvitation
    {
        $invitation = (new UserInvitation())->setEmail('am-invited' . $tag . '@example.test')
            ->setFirstName('Matrix')->setLastName('Invitee')
            ->setClient($this->ref(Client::class, 'clientA'))->setRoles(['ROLE_CLIENT'])
            ->setCreatedBy($this->ref(User::class, 'admin'));
        $invitation->generateToken();
        $invitation->setDefaultExpiration();

        return $invitation;
    }

    // --- cleanup ----------------------------------------------------------------------

    /** @return int[] */
    private function actorOrderIds(Connection $conn): array
    {
        return array_map('intval', $conn->fetchFirstColumn(
            'SELECT o.id FROM `order` o JOIN user u ON o.user_id = u.id WHERE u.email LIKE ?',
            ['am-%-' . self::$suffix . '@example.test']
        ));
    }

    /** @param list<array{string,int|string}> $rows */
    private static function deleteRows(Connection $conn, array $rows): void
    {
        // One row that cannot be deleted must not keep the others in the database.
        $failure = null;
        foreach (array_reverse($rows) as [$table, $id]) {
            try {
                self::deleteRow($conn, $table, $id);
            } catch (\Throwable $e) {
                $failure ??= $e;
            }
        }
        if ($failure !== null) {
            throw $failure;
        }
    }

    private static function deleteRow(Connection $conn, string $table, int|string $id): void
    {
        // Children without ON DELETE CASCADE go first.
        if ($table === 'order') {
            $conn->executeStatement('DELETE FROM order_item WHERE order_ref_id = ?', [$id]);
            $conn->executeStatement('DELETE FROM order_log WHERE order_id = ?', [$id]);
        }
        if ($table === 'user') {
            $conn->executeStatement('DELETE FROM password_reset_token WHERE user_id = ? OR created_by_id = ?', [$id, $id]);
        }
        $conn->executeStatement(sprintf('DELETE FROM `%s` WHERE id = ?', $table), [$id]);

        // Notifications queued for the row. The serialized message holds the id as
        // <property>\";i:<id>; (two escape characters, matched by "__").
        $property = ['order' => 'orderId', 'user_invitation' => 'invitationId', 'user' => 'userId'][$table] ?? null;
        if ($property !== null) {
            $conn->executeStatement(
                'DELETE FROM messenger_messages WHERE body LIKE ?',
                ['%' . $property . '__;i:' . $id . ';%']
            );
        }
    }

    /** Queued notifications (order, invitation, ticket and reset mails) of this run's fixtures. */
    private static function deleteMessages(Connection $conn): void
    {
        $conn->executeStatement('DELETE FROM messenger_messages WHERE body LIKE ?', ['%' . self::$suffix . '%']);
    }

    // --- helpers ----------------------------------------------------------------------

    private static function routeOf(string $row): string
    {
        return trim(explode('|', $row)[0]);
    }

    /** Regular expression for a route path, with every placeholder matching one segment. */
    private static function pathPattern(string $routePath): string
    {
        $path = str_replace(['{._format}', '.{_format}'], '', $routePath);
        $quoted = preg_replace('/\\\\\{\w+\\\\\}/', '[^/]+', preg_quote($path, '#'));

        return '#^' . $quoted . '(\.\w+)?$#';
    }
}
