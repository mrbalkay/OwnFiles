namespace Own.Core.Tests;

public class SmokeTests
{
    [Fact]
    public void Derleme_Calisir() => Assert.Equal("Own", Own.Core.Product.Name);
}
