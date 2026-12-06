// The money rule of a bill, the same as App\Services\Orders\Bill on the server (which prices every order in the end):
// the service charge is taken in the hall only, on the food after every discount; the tax on that food plus the
// service. Each is rounded to the piaster as the server rounds it (the service first, then the tax on food plus that
// rounded service), so the total a page shows is the total the order gets. `rates` is the page's { service, tax } in
// percent (12 for 12%).
const piasters = (n) => Math.round(Number((n * 100).toFixed(6))) / 100;

export function charges(food, dineIn, rates) {
    const service = dineIn ? piasters(food * (Number(rates.service) || 0) / 100) : 0;
    const tax = piasters((food + service) * (Number(rates.tax) || 0) / 100);
    return { service, tax };
}
