using System.ComponentModel.DataAnnotations;
using GymPlatform.Domain.Entities;
using GymPlatform.Infrastructure;
using Microsoft.EntityFrameworkCore;
namespace GymPlatform.Api.Services;

public record PublicPriceInput([Required] string Id, decimal StandardPrice, decimal PromotionalPrice);
public record PublicPricingInput(bool Visible, bool PromotionEnabled, [Required, MaxLength(150)] string PromotionTitle, [Required, RegularExpression("Percentage|Custom")] string PromotionMode, decimal Percentage, [Required] List<PublicPriceInput> Prices);
public class PublicPricingService(GymDbContext db, TimeProvider clock)
{
    public async Task<object> Read(bool management)
    {
        var settings = await db.Set<PublicPricingSettings>().AsNoTracking().SingleAsync();
        var prices = await db.Set<PublicPrice>().AsNoTracking().OrderBy(x => x.Id).ToListAsync();
        return View(settings, prices, management);
    }
    static object View(PublicPricingSettings s, List<PublicPrice> prices, bool management) => new {
        s.Visible, s.PromotionEnabled, s.PromotionTitle, s.PromotionMode, s.Percentage,
        prices = (management || s.Visible ? prices : []).Select(p => new {
            p.Id, p.StandardPrice, promotionalPrice = management ? p.PromotionalPrice : s.PromotionEnabled ? Effective(s, p) : p.StandardPrice,
            price = s.PromotionEnabled ? Effective(s, p) : p.StandardPrice
        })
    };
    static decimal Effective(PublicPricingSettings s, PublicPrice p) => s.PromotionMode == "Percentage" ? decimal.Round(p.StandardPrice * (100 - s.Percentage) / 100, 3, MidpointRounding.AwayFromZero) : p.PromotionalPrice;
    async Task Validate(PublicPricingInput input)
    {
        var ids = await db.Set<PublicPrice>().Select(x => x.Id).ToListAsync();
        if (input.Percentage < 0 || input.Percentage > 100 || decimal.Round(input.Percentage, 2) != input.Percentage || input.PromotionMode is not ("Percentage" or "Custom") || (input.PromotionEnabled && string.IsNullOrWhiteSpace(input.PromotionTitle))) throw new ApiException(400, "Promotion invalide : intitulé requis et pourcentage entre 0 et 100 (deux décimales maximum).");
        if (input.Prices.Count != ids.Count || input.Prices.Select(x => x.Id).Distinct().Count() != ids.Count || input.Prices.Any(x => !ids.Contains(x.Id))) throw new ApiException(400, "Conservez toutes les formules existantes, sans ajout ni doublon.");
        if (input.Prices.Any(p => p.StandardPrice < 0 || p.PromotionalPrice < 0 || p.StandardPrice > 999999999 || p.PromotionalPrice > 999999999 || decimal.Round(p.StandardPrice, 3) != p.StandardPrice || decimal.Round(p.PromotionalPrice, 3) != p.PromotionalPrice || (input.PromotionEnabled && input.PromotionMode == "Custom" && p.PromotionalPrice > p.StandardPrice))) throw new ApiException(400, "Montant invalide : prix positifs ou nuls, trois décimales maximum, promotion inférieure ou égale au tarif standard.");
    }
    static PublicPricingSettings Settings(PublicPricingInput i) => new() { Visible = i.Visible, PromotionEnabled = i.PromotionEnabled, PromotionTitle = i.PromotionTitle.Trim(), PromotionMode = i.PromotionMode, Percentage = i.Percentage };
    public async Task<object> Preview(PublicPricingInput input)
    {
        await Validate(input); return View(Settings(input), input.Prices.Select(p => new PublicPrice { Id = p.Id, StandardPrice = p.StandardPrice, PromotionalPrice = p.PromotionalPrice }).ToList(), true);
    }
    public async Task<object> Save(PublicPricingInput input, Guid actor)
    {
        await using var tx = await db.Database.BeginTransactionAsync();
        await db.Set<PublicPricingSettings>().ExecuteUpdateAsync(u => u.SetProperty(x => x.Visible, x => x.Visible));
        await Validate(input);
        var old = await Read(true);
        var settings = await db.Set<PublicPricingSettings>().SingleAsync(); db.Entry(settings).CurrentValues.SetValues(Settings(input));
        var prices = await db.Set<PublicPrice>().ToListAsync();
        foreach (var p in prices) { var value = input.Prices.Single(i => i.Id == p.Id); p.StandardPrice = value.StandardPrice; p.PromotionalPrice = value.PromotionalPrice; }
        db.Add(new SpinAudit { ActorUserId = actor, Action = "PublicPricingChanged", EntityType = "PublicPricing", EntityId = "1", CreatedAt = clock.GetUtcNow().UtcDateTime, Details = System.Text.Json.JsonSerializer.Serialize(new { before = old, after = input }) });
        await db.SaveChangesAsync(); await tx.CommitAsync(); return await Read(true);
    }
}
