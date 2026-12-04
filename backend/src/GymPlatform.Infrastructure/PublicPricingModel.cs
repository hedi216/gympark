using GymPlatform.Domain.Entities;
using Microsoft.EntityFrameworkCore;
namespace GymPlatform.Infrastructure;
internal static class PublicPricingModel
{
    public static void Configure(ModelBuilder b)
    {
        b.Entity<PublicPricingSettings>().ToTable("PublicPricingSettings", t => t.HasCheckConstraint("CK_PublicPricing", "\"Id\" = 1 AND \"Percentage\" >= 0 AND \"Percentage\" <= 100 AND \"PromotionMode\" IN ('Percentage','Custom')"));
        b.Entity<PublicPricingSettings>().Property(x => x.Id).ValueGeneratedNever();
        b.Entity<PublicPricingSettings>().Property(x => x.Percentage).HasPrecision(5, 2);
        b.Entity<PublicPricingSettings>().Property(x => x.PromotionTitle).HasMaxLength(150);
        b.Entity<PublicPricingSettings>().HasData(new PublicPricingSettings());
        b.Entity<PublicPrice>().ToTable("PublicPrices", t => t.HasCheckConstraint("CK_PublicPrice", "\"StandardPrice\" >= 0 AND \"PromotionalPrice\" >= 0"));
        b.Entity<PublicPrice>().Property(x => x.StandardPrice).HasPrecision(12, 3);
        b.Entity<PublicPrice>().Property(x => x.PromotionalPrice).HasPrecision(12, 3);
        // Original public catalogue prices from config/gym-park.json, unchanged formulas.
        b.Entity<PublicPrice>().HasData(
            new PublicPrice { Id = "matin-1", StandardPrice = 80m, PromotionalPrice = 80m },
            new PublicPrice { Id = "matin-3", StandardPrice = 210m, PromotionalPrice = 210m },
            new PublicPrice { Id = "libre-1", StandardPrice = 130m, PromotionalPrice = 130m },
            new PublicPrice { Id = "libre-3", StandardPrice = 320m, PromotionalPrice = 280m },
            new PublicPrice { Id = "libre-6", StandardPrice = 530m, PromotionalPrice = 450m },
            new PublicPrice { Id = "libre-12", StandardPrice = 890m, PromotionalPrice = 710m },
            new PublicPrice { Id = "seances-20", StandardPrice = 200m, PromotionalPrice = 200m },
            new PublicPrice { Id = "court-2", StandardPrice = 70m, PromotionalPrice = 70m });
    }
}
