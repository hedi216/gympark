namespace GymPlatform.Domain.Entities;
public class PublicPricingSettings
{
    public int Id { get; set; } = 1;
    public bool Visible { get; set; } = true;
    public bool PromotionEnabled { get; set; }
    public string PromotionTitle { get; set; } = "Votre prochaine étape, à prix spécial.";
    public string PromotionMode { get; set; } = "Custom";
    public decimal Percentage { get; set; } = 20;
}
public class PublicPrice
{
    public string Id { get; set; } = "";
    public decimal StandardPrice { get; set; }
    public decimal PromotionalPrice { get; set; }
}
