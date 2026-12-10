import tn.gympark.app.NavigationPolicy;
import tn.gympark.app.NavigationPolicy.Destination;

public final class NavigationPolicyTest {
    private static int checks;
    private static void check(boolean condition, String message) {
        checks++; if (!condition) throw new AssertionError(message);
    }
    public static void main(String[] args) {
        NavigationPolicy local = new NavigationPolicy("http://192.168.1.198:5180/connexion", true);
        NavigationPolicy production = new NavigationPolicy("https://app.gympark.tn", false);
        for (String path : new String[]{"/connexion", "/changer-mot-de-passe", "/mot-de-passe-oublie", "/espace-membre", "/espace-membre/reserver", "/espace-membre/reservations", "/equipe", "/equipe/adherents", "/equipe/employes", "/equipe/salle", "/equipe/seances", "/equipe/reservations?session=123", "/equipe/parametres", "/equipe/historique"}) {
            check(local.classify(path)==Destination.APP,"Debug app path "+path);
            check(production.classify(path)==Destination.APP,"Release app path "+path);
        }
        for (String path : new String[]{"/rejoindre", "/#club", "/club", "/abonnements", "/contact", "/equipe-publique"})
            check(production.classify(path)!=Destination.APP,"Public route must not stay in WebView "+path);
        check(production.classify("https://app.gympark.tn/equipe/%2e%2e/rejoindre")==Destination.BLOCKED,"Encoded path traversal");
        check(local.classify("/")==Destination.LOGIN,"Old root returns to login");
        check(production.loginUrl().equals("https://app.gympark.tn/connexion"),"Production starts at login");
        check(local.classify("https://wa.me/21620123456?text=Gym%20Park")==Destination.EXTERNAL,"WhatsApp HTTPS");
        check(local.classify("whatsapp://send?phone=21620123456")==Destination.EXTERNAL,"WhatsApp app");
        check(local.classify("mailto:club@example.org")==Destination.EXTERNAL,"Mail app");
        check(production.classify("https://www.gympark.tn")==Destination.EXTERNAL,"Marketing outside the app");
        check(local.classify("http://192.168.1.198:9999/connexion")==Destination.EXTERNAL,"Different port is another origin");
        check(production.classify("https://app.gympark.tn:443/connexion")==Destination.APP,"Default HTTPS port");
        for (String url : new String[]{"http://app.gympark.tn/connexion", "javascript:alert(1)", "file:///data/private", "content://private", "intent://arbitrary", "https://user:password@app.gympark.tn/connexion"})
            check(production.classify(url)==Destination.BLOCKED,"Unsafe navigation "+url);
        boolean rejected=false;
        try { new NavigationPolicy("http://app.gympark.tn",false); } catch (IllegalArgumentException expected) { rejected=true; }
        check(rejected,"Release cannot configure HTTP");
        check(NavigationPolicy.isHome("https://app.gympark.tn/equipe"),"Team home exits instead of login loop");
        check(NavigationPolicy.isHome("https://app.gympark.tn/espace-membre"),"Member home exits");
        check(!NavigationPolicy.isHome("https://app.gympark.tn/equipe/salle"),"Child page returns in history");
        System.out.println(checks+" navigation checks passed.");
    }
}
