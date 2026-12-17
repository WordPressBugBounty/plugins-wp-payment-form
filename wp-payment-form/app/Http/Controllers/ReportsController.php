<?php 
namespace WPPayForm\App\Http\Controllers;

use WPPayForm\App\Models\Reports;
use WPPayForm\App\Models\Customers;
use WPPayForm\App\Services\AccessControl;


class ReportsController extends Controller
{

    public function getReports()
	{
        return (new Reports())->getReports();
	}

	public function getCustomerAndSubmissionReports()
	{
        return Reports::getCustomerAndSubmissionReports();
	}

	public function getStatistics()
	{
		return (new Reports())->getStatistics();
	}

	public function getRecentRevenue()
	{
		return (new Reports())->getRecentRevenue();
	}

	public function topCustomers()
	{
		$request = $this->request;
		return (new Reports())->topCustomers($request);
	}

	public function customers()
	{
		$request = $this->request;
		return (new Customers())->index($request);
	}

	public function customer($customerEmail = null)
	{
        $this->assertPaymatticAdmin();
        $customerEmail = $this->customerEmail($customerEmail);
        if ($customerEmail === '') {
            return $this->sendError(['message' => __('Invalid customer email.', 'wp-payment-form')], 422);
        }
		return (new Customers())->customer($customerEmail, 'yes');
	}

	public function customerProfile($customerEmail = null)
	{
        $this->assertPaymatticAdmin();
        $customerEmail = $this->customerEmail($customerEmail);
        if ($customerEmail === '') {
            return $this->sendError(['message' => __('Invalid customer email.', 'wp-payment-form')], 422);
        }
		return (new Customers())->customerProfile($customerEmail);
	}

	public function customerEngagements($customerEmail = null)
	{
        $this->assertPaymatticAdmin();
        $customerEmail = $this->customerEmail($customerEmail);
        if ($customerEmail === '') {
            return $this->sendError(['message' => __('Invalid customer email.', 'wp-payment-form')], 422);
        }
		return (new Customers())->customerEngagements($customerEmail);
	}

    /**
     * The customer email the request names; '' when it names no valid one.
     *
     * The address must already be sanitize_email()-clean: an invalid value
     * such as "jane@example.com?" would otherwise sanitize into a different,
     * valid address and select that customer. The customer list may send the
     * entity-encoded form WordPress stores for an account email
     * ("jane&amp;team@"), so decode it first; Customers matches both forms.
     *
     * The reports/customer routes take it from the "email" query arg, which
     * PHP decodes exactly once in both permalink modes. Pro releases from
     * before lite 4.6.30 still register dashboard/customers/{customer_email}
     * and pass it as a path segment.
     *
     * @param  string|null $routeEmail The path segment, when the route has one.
     * @return string
     */
    private function customerEmail($routeEmail)
    {
        $email = $routeEmail === null ? $this->request->get('email', '') : $routeEmail;

        if (!is_string($email)) {
            return '';
        }

        $email = wp_specialchars_decode($email, ENT_QUOTES);
        if (sanitize_email($email) !== $email) {
            return '';
        }

        return $email;
    }

    /**
     * reports/customer* already sits behind AdminPolicy. Pro releases from before
     * lite 4.6.30 also route dashboard/customers/{customer_email} here, behind
     * FrontendUserPolicy. No dashboard screen calls them, and the email they
     * take proves nothing, so refuse dashboard users here.
     *
     * Remove once the minimum supported Pro version gates those routes to lite < 4.6.30.
     */
    private function assertPaymatticAdmin()
    {
        if (!AccessControl::isPaymatticAdmin()) {
            wp_send_json_error(
                ['message' => __('You do not have permission to access this customer.', 'wp-payment-form')],
                403
            );
        }
    }
}
