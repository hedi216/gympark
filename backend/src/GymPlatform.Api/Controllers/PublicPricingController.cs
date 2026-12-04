using GymPlatform.Api.Auth;
using GymPlatform.Api.Services;
using Microsoft.AspNetCore.Authorization;
using Microsoft.AspNetCore.Mvc;
namespace GymPlatform.Api.Controllers;
[ApiController, Route("api/public/pricing")]
public class PublicPricingController(PublicPricingService service) : ControllerBase
{
    [HttpGet, AllowAnonymous] public Task<object> Get() => service.Read(false);
}
[ApiController, Route("api/settings/pricing"), Authorize(Policy = Policies.Admin)]
public class PricingSettingsController(PublicPricingService service) : ControllerBase
{
    [HttpGet] public Task<object> Get() => service.Read(true);
    [HttpPut] public Task<object> Save(PublicPricingInput input) => service.Save(input, User.UserId());
    [HttpPost("preview")] public Task<object> Preview(PublicPricingInput input) => service.Preview(input);
}
