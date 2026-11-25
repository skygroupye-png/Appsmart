package com.example.ui.components

import androidx.compose.animation.AnimatedContent
import androidx.compose.foundation.BorderStroke
import androidx.compose.foundation.background
import androidx.compose.foundation.horizontalScroll
import androidx.compose.foundation.layout.Arrangement
import androidx.compose.foundation.layout.Box
import androidx.compose.foundation.layout.Column
import androidx.compose.foundation.layout.ExperimentalLayoutApi
import androidx.compose.foundation.layout.FlowRow
import androidx.compose.foundation.layout.PaddingValues
import androidx.compose.foundation.layout.Row
import androidx.compose.foundation.layout.Spacer
import androidx.compose.foundation.layout.fillMaxWidth
import androidx.compose.foundation.layout.height
import androidx.compose.foundation.layout.padding
import androidx.compose.foundation.layout.size
import androidx.compose.foundation.layout.width
import androidx.compose.foundation.rememberScrollState
import androidx.compose.foundation.shape.RoundedCornerShape
import androidx.compose.material.icons.Icons
import androidx.compose.material.icons.automirrored.filled.OpenInNew
import androidx.compose.material.icons.automirrored.filled.Sort
import androidx.compose.material.icons.automirrored.filled.ViewList
import androidx.compose.material.icons.filled.Category
import androidx.compose.material.icons.filled.ContentCopy
import androidx.compose.material.icons.filled.GridView
import androidx.compose.material.icons.filled.Inventory2
import androidx.compose.material.icons.filled.ShoppingBag
import androidx.compose.material.icons.filled.TextSnippet
import androidx.compose.material.icons.filled.WarningAmber
import androidx.compose.material3.AssistChip
import androidx.compose.material3.Button
import androidx.compose.material3.ButtonDefaults
import androidx.compose.material3.FilterChip
import androidx.compose.material3.HorizontalDivider
import androidx.compose.material3.Icon
import androidx.compose.material3.IconButton
import androidx.compose.material3.MaterialTheme
import androidx.compose.material3.OutlinedButton
import androidx.compose.material3.Surface
import androidx.compose.material3.Text
import androidx.compose.material3.minimumInteractiveComponentSize
import androidx.compose.runtime.Composable
import androidx.compose.runtime.getValue
import androidx.compose.runtime.mutableStateOf
import androidx.compose.runtime.remember
import androidx.compose.runtime.saveable.rememberSaveable
import androidx.compose.runtime.setValue
import androidx.compose.ui.Alignment
import androidx.compose.ui.Modifier
import androidx.compose.ui.draw.clip
import androidx.compose.ui.graphics.Brush
import androidx.compose.ui.graphics.Color
import androidx.compose.ui.layout.ContentScale
import androidx.compose.ui.platform.LocalUriHandler
import androidx.compose.ui.platform.testTag
import androidx.compose.ui.text.font.FontWeight
import androidx.compose.ui.text.style.TextOverflow
import androidx.compose.ui.unit.dp
import coil.compose.AsyncImage
import com.example.engine.CategoryCardPayload
import com.example.engine.ProductMessage

enum class AlternativeDisplayMode(val labelAr: String) {
    CARDS("بطاقات"),
    COMPACT_LIST("قائمة مختصرة"),
    TEXT_SUMMARY("عرض نصي")
}

enum class AlternativeSortMode(val labelAr: String) {
    DEFAULT("المقترح"),
    PRICE_ASC("الأقل سعراً")
}

@Composable
fun MatchedProductCard(
    product: ProductMessage,
    onCopyUrl: (String) -> Unit,
    modifier: Modifier = Modifier
) {
    val uriHandler = LocalUriHandler.current
    val priceLine = remember(product.price, product.currency) {
        ProductMessage.formatPriceLine(product.price, product.currency)
    }

    Surface(
        shape = RoundedCornerShape(14.dp),
        color = MaterialTheme.colorScheme.surface,
        tonalElevation = 2.dp,
        border = BorderStroke(1.dp, MaterialTheme.colorScheme.primary.copy(alpha = 0.30f)),
        modifier = modifier
            .fillMaxWidth()
            .testTag("matched_product_card")
    ) {
        Column(
            modifier = Modifier.padding(12.dp),
            verticalArrangement = Arrangement.spacedBy(10.dp)
        ) {
            Row(
                modifier = Modifier.fillMaxWidth(),
                horizontalArrangement = Arrangement.spacedBy(12.dp),
                verticalAlignment = Alignment.CenterVertically
            ) {
                Box(
                    modifier = Modifier
                        .size(72.dp)
                        .clip(RoundedCornerShape(12.dp))
                        .background(MaterialTheme.colorScheme.primaryContainer.copy(alpha = 0.4f)),
                    contentAlignment = Alignment.Center
                ) {
                    Icon(
                        imageVector = Icons.Filled.ShoppingBag,
                        contentDescription = null,
                        tint = MaterialTheme.colorScheme.primary,
                        modifier = Modifier.size(28.dp)
                    )
                    if (!product.imageUrl.isNullOrBlank()) {
                        AsyncImage(
                            model = product.imageUrl,
                            contentDescription = product.productName,
                            contentScale = ContentScale.Crop,
                            modifier = Modifier
                                .size(72.dp)
                                .clip(RoundedCornerShape(12.dp))
                        )
                    }
                }

                Column(
                    modifier = Modifier.weight(1f),
                    verticalArrangement = Arrangement.spacedBy(4.dp)
                ) {
                    Surface(
                        color = MaterialTheme.colorScheme.primaryContainer,
                        shape = RoundedCornerShape(50.dp)
                    ) {
                        Text(
                            text = product.storeName.ifBlank { "بطاقة المنتج المتوفر" },
                            style = MaterialTheme.typography.labelSmall,
                            fontWeight = FontWeight.SemiBold,
                            color = MaterialTheme.colorScheme.onPrimaryContainer,
                            maxLines = 1,
                            overflow = TextOverflow.Ellipsis,
                            modifier = Modifier.padding(horizontal = 8.dp, vertical = 2.dp)
                        )
                    }

                    Text(
                        text = BidiDisplayFormatter.isolateTokensInRtlText(product.productName),
                        style = MaterialTheme.typography.titleSmall,
                        fontWeight = FontWeight.Bold,
                        color = MaterialTheme.colorScheme.onSurface,
                        maxLines = 2,
                        overflow = TextOverflow.Ellipsis
                    )

                    if (!priceLine.isNullOrBlank()) {
                        Text(
                            text = BidiDisplayFormatter.isolateTokensInRtlText(priceLine),
                            style = MaterialTheme.typography.labelLarge,
                            fontWeight = FontWeight.Bold,
                            color = MaterialTheme.colorScheme.primary
                        )
                    }
                }
            }

            if (!product.shortDescription.isNullOrBlank()) {
                Text(
                    text = BidiDisplayFormatter.isolateTokensInRtlText(product.shortDescription),
                    style = MaterialTheme.typography.bodySmall,
                    color = MaterialTheme.colorScheme.onSurfaceVariant,
                    maxLines = 2,
                    overflow = TextOverflow.Ellipsis
                )
            }

            val url = product.productUrl?.takeIf { ProductMessage.isValidWebUrl(it) }
            if (url != null) {
                Row(
                    modifier = Modifier.fillMaxWidth(),
                    horizontalArrangement = Arrangement.spacedBy(8.dp)
                ) {
                    Button(
                        onClick = { runCatching { uriHandler.openUri(url) } },
                        contentPadding = PaddingValues(horizontal = 12.dp, vertical = 8.dp),
                        modifier = Modifier
                            .weight(1f)
                            .minimumInteractiveComponentSize()
                            .testTag("matched_product_open_button")
                    ) {
                        Icon(
                            imageVector = Icons.AutoMirrored.Filled.OpenInNew,
                            contentDescription = null,
                            modifier = Modifier.size(16.dp)
                        )
                        Spacer(modifier = Modifier.width(6.dp))
                        Text("عرض المنتج", maxLines = 1)
                    }
                    OutlinedButton(
                        onClick = { onCopyUrl(url) },
                        contentPadding = PaddingValues(horizontal = 12.dp, vertical = 8.dp),
                        modifier = Modifier
                            .minimumInteractiveComponentSize()
                            .testTag("matched_product_copy_button")
                    ) {
                        Icon(
                            imageVector = Icons.Filled.ContentCopy,
                            contentDescription = "نسخ رابط المنتج",
                            modifier = Modifier.size(16.dp)
                        )
                    }
                }
            }
        }
    }
}

@Composable
fun CategoryIntroCard(
    card: CategoryCardPayload,
    productNotFound: Boolean,
    requestedProductName: String,
    onCopyUrl: (String) -> Unit,
    modifier: Modifier = Modifier
) {
    val uriHandler = LocalUriHandler.current

    Column(
        modifier = modifier.fillMaxWidth(),
        verticalArrangement = Arrangement.spacedBy(8.dp)
    ) {
        if (productNotFound) {
            Surface(
                color = MaterialTheme.colorScheme.tertiaryContainer.copy(alpha = 0.72f),
                shape = RoundedCornerShape(12.dp),
                border = BorderStroke(0.8.dp, MaterialTheme.colorScheme.tertiary.copy(alpha = 0.45f)),
                modifier = Modifier
                    .fillMaxWidth()
                    .testTag("product_not_found_banner")
            ) {
                Row(
                    modifier = Modifier.padding(horizontal = 10.dp, vertical = 8.dp),
                    horizontalArrangement = Arrangement.spacedBy(8.dp),
                    verticalAlignment = Alignment.CenterVertically
                ) {
                    Icon(
                        imageVector = Icons.Filled.WarningAmber,
                        contentDescription = "غير متوفر حالياً",
                        tint = MaterialTheme.colorScheme.tertiary,
                        modifier = Modifier.size(18.dp)
                    )
                    Text(
                        text = BidiDisplayFormatter.isolateTokensInRtlText(
                            "«${requestedProductName.ifBlank { "المنتج المطلوب" }}» غير متوفر حالياً — إليك القسم ذو الصلة والبدائل المتاحة:"
                        ),
                        style = MaterialTheme.typography.labelMedium,
                        fontWeight = FontWeight.Medium,
                        color = MaterialTheme.colorScheme.onTertiaryContainer
                    )
                }
            }
        }

        val hasCustomImage = !card.imageUrl.isNullOrBlank()

        Surface(
            shape = RoundedCornerShape(16.dp),
            color = MaterialTheme.colorScheme.surface,
            tonalElevation = 2.dp,
            border = BorderStroke(1.2.dp, MaterialTheme.colorScheme.secondary.copy(alpha = 0.45f)),
            modifier = Modifier
                .fillMaxWidth()
                .testTag("category_intro_card")
        ) {
            Column(modifier = Modifier.fillMaxWidth()) {
                if (hasCustomImage) {
                    Box(
                        modifier = Modifier
                            .fillMaxWidth()
                            .height(160.dp)
                            .background(MaterialTheme.colorScheme.secondaryContainer.copy(alpha = 0.55f))
                            .testTag("category_intro_card_image_banner")
                    ) {
                        Icon(
                            imageVector = Icons.Filled.Category,
                            contentDescription = null,
                            tint = MaterialTheme.colorScheme.secondary.copy(alpha = 0.55f),
                            modifier = Modifier
                                .size(36.dp)
                                .align(Alignment.Center)
                        )
                        AsyncImage(
                            model = card.imageUrl,
                            contentDescription = card.title,
                            contentScale = ContentScale.Crop,
                            modifier = Modifier.matchParentSize()
                        )
                        Box(
                            modifier = Modifier
                                .matchParentSize()
                                .background(
                                    Brush.verticalGradient(
                                        colors = listOf(
                                            Color.Transparent,
                                            Color.Black.copy(alpha = 0.35f)
                                        )
                                    )
                                )
                        )
                        Surface(
                            color = MaterialTheme.colorScheme.secondaryContainer.copy(alpha = 0.94f),
                            shape = RoundedCornerShape(50.dp),
                            modifier = Modifier
                                .align(Alignment.TopStart)
                                .padding(10.dp)
                        ) {
                            Text(
                                text = if (productNotFound) "التصنيف ذو الصلة" else "بطاقة التصنيف",
                                style = MaterialTheme.typography.labelSmall,
                                fontWeight = FontWeight.SemiBold,
                                color = MaterialTheme.colorScheme.onSecondaryContainer,
                                modifier = Modifier.padding(horizontal = 10.dp, vertical = 4.dp)
                            )
                        }
                    }
                }

                Column(
                    modifier = Modifier.padding(12.dp),
                    verticalArrangement = Arrangement.spacedBy(10.dp)
                ) {
                    Row(
                        modifier = Modifier.fillMaxWidth(),
                        horizontalArrangement = Arrangement.spacedBy(10.dp),
                        verticalAlignment = Alignment.CenterVertically
                    ) {
                        if (!hasCustomImage) {
                            Box(
                                modifier = Modifier
                                    .size(56.dp)
                                    .clip(RoundedCornerShape(12.dp))
                                    .background(MaterialTheme.colorScheme.secondaryContainer.copy(alpha = 0.65f)),
                                contentAlignment = Alignment.Center
                            ) {
                                Icon(
                                    imageVector = Icons.Filled.Category,
                                    contentDescription = card.title,
                                    tint = MaterialTheme.colorScheme.secondary,
                                    modifier = Modifier.size(26.dp)
                                )
                            }
                        }

                        Column(
                            modifier = Modifier.weight(1f),
                            verticalArrangement = Arrangement.spacedBy(3.dp)
                        ) {
                            if (!hasCustomImage) {
                                Surface(
                                    color = MaterialTheme.colorScheme.secondaryContainer,
                                    shape = RoundedCornerShape(50.dp)
                                ) {
                                    Text(
                                        text = if (productNotFound) "التصنيف ذو الصلة" else "بطاقة التصنيف",
                                        style = MaterialTheme.typography.labelSmall,
                                        fontWeight = FontWeight.SemiBold,
                                        color = MaterialTheme.colorScheme.onSecondaryContainer,
                                        modifier = Modifier.padding(horizontal = 8.dp, vertical = 2.dp)
                                    )
                                }
                            }

                            Text(
                                text = BidiDisplayFormatter.isolateTokensInRtlText(card.title),
                                style = MaterialTheme.typography.titleMedium,
                                fontWeight = FontWeight.Bold,
                                color = MaterialTheme.colorScheme.onSurface,
                                maxLines = 2,
                                overflow = TextOverflow.Ellipsis
                            )

                            if (card.subtitle.isNotBlank() && card.subtitle != card.title) {
                                Text(
                                    text = BidiDisplayFormatter.isolateTokensInRtlText(card.subtitle),
                                    style = MaterialTheme.typography.labelSmall,
                                    color = MaterialTheme.colorScheme.onSurfaceVariant,
                                    maxLines = 1,
                                    overflow = TextOverflow.Ellipsis
                                )
                            }

                            if (card.productCount > 0) {
                                Text(
                                    text = "${card.productCount} منتج متاح في القسم",
                                    style = MaterialTheme.typography.labelSmall,
                                    color = MaterialTheme.colorScheme.primary,
                                    fontWeight = FontWeight.Medium
                                )
                            }
                        }
                    }

                    Row(
                        modifier = Modifier.fillMaxWidth(),
                        horizontalArrangement = Arrangement.spacedBy(8.dp)
                    ) {
                        Button(
                            onClick = { runCatching { uriHandler.openUri(card.url) } },
                            colors = ButtonDefaults.buttonColors(
                                containerColor = MaterialTheme.colorScheme.secondary,
                                contentColor = MaterialTheme.colorScheme.onSecondary
                            ),
                            contentPadding = PaddingValues(horizontal = 12.dp, vertical = 8.dp),
                            modifier = Modifier
                                .weight(1f)
                                .minimumInteractiveComponentSize()
                                .testTag("category_card_open_button")
                        ) {
                            Icon(
                                imageVector = Icons.AutoMirrored.Filled.OpenInNew,
                                contentDescription = null,
                                modifier = Modifier.size(16.dp)
                            )
                            Spacer(modifier = Modifier.width(6.dp))
                            Text(
                                text = card.ctaLabel.ifBlank { "تصفح التصنيف" },
                                maxLines = 1,
                                overflow = TextOverflow.Ellipsis
                            )
                        }

                        OutlinedButton(
                            onClick = { onCopyUrl(card.url) },
                            contentPadding = PaddingValues(horizontal = 12.dp, vertical = 8.dp),
                            modifier = Modifier
                                .minimumInteractiveComponentSize()
                                .testTag("category_card_copy_button")
                        ) {
                            Icon(
                                imageVector = Icons.Filled.ContentCopy,
                                contentDescription = "نسخ رابط التصنيف",
                                modifier = Modifier.size(16.dp)
                            )
                        }
                    }
                }
            }
        }
    }
}

@OptIn(ExperimentalLayoutApi::class)
@Composable
fun AlternativeProductsSection(
    products: List<ProductMessage>,
    categoryName: String,
    productNotFound: Boolean,
    onCopyUrl: (String) -> Unit,
    onQuickFollowUp: (String) -> Unit,
    modifier: Modifier = Modifier
) {
    if (products.isEmpty()) return

    var displayMode by rememberSaveable(products.firstOrNull()?.productId) {
        mutableStateOf(AlternativeDisplayMode.CARDS)
    }
    var sortMode by rememberSaveable(products.firstOrNull()?.productId) {
        mutableStateOf(AlternativeSortMode.DEFAULT)
    }

    val displayedProducts = remember(products, sortMode) {
        when (sortMode) {
            AlternativeSortMode.DEFAULT -> products
            AlternativeSortMode.PRICE_ASC -> products.sortedBy { it.priceNumeric ?: Double.MAX_VALUE }
        }
    }
    val hasAlternativesBadge = productNotFound || products.any { it.isAlternative }

    Column(
        modifier = modifier
            .fillMaxWidth()
            .testTag("alternative_products_section"),
        verticalArrangement = Arrangement.spacedBy(8.dp)
    ) {
        HorizontalDivider(color = MaterialTheme.colorScheme.outlineVariant.copy(alpha = 0.55f))

        Text(
            text = if (hasAlternativesBadge) {
                "خيارات عرض بديلة مقترحة (${displayedProducts.size})"
            } else {
                "خيارات عرض المنتجات (${displayedProducts.size})"
            },
            style = MaterialTheme.typography.labelLarge,
            fontWeight = FontWeight.Bold,
            color = MaterialTheme.colorScheme.onSurface
        )

        // Alternative Display & Sort Controls
        Row(
            modifier = Modifier
                .fillMaxWidth()
                .horizontalScroll(rememberScrollState()),
            horizontalArrangement = Arrangement.spacedBy(6.dp),
            verticalAlignment = Alignment.CenterVertically
        ) {
            FilterChip(
                selected = displayMode == AlternativeDisplayMode.CARDS,
                onClick = { displayMode = AlternativeDisplayMode.CARDS },
                label = { Text(AlternativeDisplayMode.CARDS.labelAr, maxLines = 1) },
                leadingIcon = {
                    Icon(
                        imageVector = Icons.Filled.GridView,
                        contentDescription = null,
                        modifier = Modifier.size(16.dp)
                    )
                },
                modifier = Modifier.testTag("alt_display_mode_cards")
            )
            FilterChip(
                selected = displayMode == AlternativeDisplayMode.COMPACT_LIST,
                onClick = { displayMode = AlternativeDisplayMode.COMPACT_LIST },
                label = { Text(AlternativeDisplayMode.COMPACT_LIST.labelAr, maxLines = 1) },
                leadingIcon = {
                    Icon(
                        imageVector = Icons.AutoMirrored.Filled.ViewList,
                        contentDescription = null,
                        modifier = Modifier.size(16.dp)
                    )
                },
                modifier = Modifier.testTag("alt_display_mode_list")
            )
            FilterChip(
                selected = displayMode == AlternativeDisplayMode.TEXT_SUMMARY,
                onClick = { displayMode = AlternativeDisplayMode.TEXT_SUMMARY },
                label = { Text(AlternativeDisplayMode.TEXT_SUMMARY.labelAr, maxLines = 1) },
                leadingIcon = {
                    Icon(
                        imageVector = Icons.Filled.TextSnippet,
                        contentDescription = null,
                        modifier = Modifier.size(16.dp)
                    )
                },
                modifier = Modifier.testTag("alt_display_mode_text")
            )
            if (products.size > 1 && products.any { it.priceNumeric != null }) {
                FilterChip(
                    selected = sortMode == AlternativeSortMode.PRICE_ASC,
                    onClick = {
                        sortMode = if (sortMode == AlternativeSortMode.PRICE_ASC) {
                            AlternativeSortMode.DEFAULT
                        } else {
                            AlternativeSortMode.PRICE_ASC
                        }
                    },
                    label = { Text(AlternativeSortMode.PRICE_ASC.labelAr, maxLines = 1) },
                    leadingIcon = {
                        Icon(
                            imageVector = Icons.AutoMirrored.Filled.Sort,
                            contentDescription = null,
                            modifier = Modifier.size(16.dp)
                        )
                    },
                    modifier = Modifier.testTag("alt_sort_price")
                )
            }
        }

        AnimatedContent(targetState = displayMode, label = "alt_display_mode") { mode ->
            when (mode) {
                AlternativeDisplayMode.CARDS -> {
                    Column(verticalArrangement = Arrangement.spacedBy(8.dp)) {
                        displayedProducts.take(4).forEachIndexed { idx, prod ->
                            AlternativeProductCardItem(
                                product = prod,
                                showAlternativeTag = hasAlternativesBadge,
                                onCopyUrl = onCopyUrl,
                                index = idx
                            )
                        }
                    }
                }

                AlternativeDisplayMode.COMPACT_LIST -> {
                    Surface(
                        color = MaterialTheme.colorScheme.surface,
                        shape = RoundedCornerShape(12.dp),
                        border = BorderStroke(0.75.dp, MaterialTheme.colorScheme.outlineVariant)
                    ) {
                        Column(modifier = Modifier.padding(8.dp)) {
                            displayedProducts.take(5).forEachIndexed { idx, prod ->
                                CompactAlternativeRow(
                                    product = prod,
                                    onCopyUrl = onCopyUrl
                                )
                                if (idx < displayedProducts.take(5).lastIndex) {
                                    HorizontalDivider(
                                        modifier = Modifier.padding(vertical = 4.dp),
                                        color = MaterialTheme.colorScheme.outlineVariant.copy(alpha = 0.45f)
                                    )
                                }
                            }
                        }
                    }
                }

                AlternativeDisplayMode.TEXT_SUMMARY -> {
                    val summaryText = remember(displayedProducts) {
                        displayedProducts.joinToString("\n\n") { prod ->
                            val pricePart = ProductMessage.formatPriceLine(prod.price, prod.currency)
                                ?.let { " — $it" }
                                .orEmpty()
                            val urlPart = prod.productUrl?.let { "\n$it" }.orEmpty()
                            "• ${prod.productName}$pricePart$urlPart"
                        }
                    }
                    Surface(
                        color = MaterialTheme.colorScheme.surface,
                        shape = RoundedCornerShape(12.dp),
                        border = BorderStroke(0.75.dp, MaterialTheme.colorScheme.outlineVariant)
                    ) {
                        Column(
                            modifier = Modifier.padding(10.dp),
                            verticalArrangement = Arrangement.spacedBy(6.dp)
                        ) {
                            Text(
                                text = BidiDisplayFormatter.isolateTokensInRtlText(summaryText),
                                style = MaterialTheme.typography.bodySmall,
                                color = MaterialTheme.colorScheme.onSurface
                            )
                            OutlinedButton(
                                onClick = { onCopyUrl(summaryText) },
                                modifier = Modifier
                                    .align(Alignment.End)
                                    .minimumInteractiveComponentSize()
                            ) {
                                Icon(
                                    imageVector = Icons.Filled.ContentCopy,
                                    contentDescription = null,
                                    modifier = Modifier.size(16.dp)
                                )
                                Spacer(modifier = Modifier.width(6.dp))
                                Text("نسخ القائمة")
                            }
                        }
                    }
                }
            }
        }

        if (hasAlternativesBadge) {
            FlowRow(
                horizontalArrangement = Arrangement.spacedBy(6.dp),
                verticalArrangement = Arrangement.spacedBy(4.dp)
            ) {
                AssistChip(
                    onClick = { onQuickFollowUp("أريد خيارات أرخص سعراً") },
                    label = { Text("الأرخص سعراً") },
                    modifier = Modifier.testTag("alt_followup_cheaper")
                )
                AssistChip(
                    onClick = { onQuickFollowUp("أرسل المزيد من البدائل") },
                    label = { Text("المزيد من البدائل") },
                    modifier = Modifier.testTag("alt_followup_more")
                )
                if (categoryName.isNotBlank()) {
                    AssistChip(
                        onClick = { onQuickFollowUp("أرسل رابط قسم $categoryName") },
                        label = { Text("قسم $categoryName") },
                        modifier = Modifier.testTag("alt_followup_category")
                    )
                }
            }
        }
    }
}

@Composable
private fun AlternativeProductCardItem(
    product: ProductMessage,
    showAlternativeTag: Boolean,
    onCopyUrl: (String) -> Unit,
    index: Int
) {
    val uriHandler = LocalUriHandler.current
    val priceLine = remember(product.price, product.currency) {
        ProductMessage.formatPriceLine(product.price, product.currency)
    }

    Surface(
        color = MaterialTheme.colorScheme.surface,
        shape = RoundedCornerShape(12.dp),
        border = BorderStroke(0.75.dp, MaterialTheme.colorScheme.outlineVariant),
        modifier = Modifier
            .fillMaxWidth()
            .testTag("alt_product_card_$index")
    ) {
        Row(
            modifier = Modifier.padding(10.dp),
            horizontalArrangement = Arrangement.spacedBy(10.dp),
            verticalAlignment = Alignment.CenterVertically
        ) {
            Box(
                modifier = Modifier
                    .size(54.dp)
                    .clip(RoundedCornerShape(10.dp))
                    .background(MaterialTheme.colorScheme.surfaceVariant),
                contentAlignment = Alignment.Center
            ) {
                Icon(
                    imageVector = Icons.Filled.Inventory2,
                    contentDescription = null,
                    tint = MaterialTheme.colorScheme.onSurfaceVariant,
                    modifier = Modifier.size(22.dp)
                )
                if (!product.imageUrl.isNullOrBlank()) {
                    AsyncImage(
                        model = product.imageUrl,
                        contentDescription = product.productName,
                        contentScale = ContentScale.Crop,
                        modifier = Modifier
                            .size(54.dp)
                            .clip(RoundedCornerShape(10.dp))
                    )
                }
            }

            Column(
                modifier = Modifier.weight(1f),
                verticalArrangement = Arrangement.spacedBy(3.dp)
            ) {
                if (showAlternativeTag) {
                    val reasonText = product.alternativeReasons.firstOrNull() ?: "بديل متوفر"
                    Text(
                        text = BidiDisplayFormatter.isolateTokensInRtlText(reasonText),
                        style = MaterialTheme.typography.labelSmall,
                        fontWeight = FontWeight.SemiBold,
                        color = MaterialTheme.colorScheme.primary,
                        maxLines = 1,
                        overflow = TextOverflow.Ellipsis
                    )
                }
                Text(
                    text = BidiDisplayFormatter.isolateTokensInRtlText(product.productName),
                    style = MaterialTheme.typography.bodyMedium,
                    fontWeight = FontWeight.SemiBold,
                    color = MaterialTheme.colorScheme.onSurface,
                    maxLines = 2,
                    overflow = TextOverflow.Ellipsis
                )
                if (!priceLine.isNullOrBlank()) {
                    Text(
                        text = BidiDisplayFormatter.isolateTokensInRtlText(priceLine),
                        style = MaterialTheme.typography.labelMedium,
                        fontWeight = FontWeight.Bold,
                        color = MaterialTheme.colorScheme.secondary
                    )
                }
            }

            val url = product.productUrl?.takeIf { ProductMessage.isValidWebUrl(it) }
            if (url != null) {
                Column(horizontalAlignment = Alignment.End) {
                    IconButton(
                        onClick = { runCatching { uriHandler.openUri(url) } },
                        modifier = Modifier.minimumInteractiveComponentSize()
                    ) {
                        Icon(
                            imageVector = Icons.AutoMirrored.Filled.OpenInNew,
                            contentDescription = "عرض ${product.productName}",
                            tint = MaterialTheme.colorScheme.primary
                        )
                    }
                }
            } else {
                IconButton(
                    onClick = { onCopyUrl(product.productName) },
                    modifier = Modifier.minimumInteractiveComponentSize()
                ) {
                    Icon(
                        imageVector = Icons.Filled.ContentCopy,
                        contentDescription = "نسخ اسم المنتج",
                        tint = MaterialTheme.colorScheme.onSurfaceVariant
                    )
                }
            }
        }
    }
}

@Composable
private fun CompactAlternativeRow(
    product: ProductMessage,
    onCopyUrl: (String) -> Unit
) {
    val uriHandler = LocalUriHandler.current
    val priceLine = remember(product.price, product.currency) {
        ProductMessage.formatPriceLine(product.price, product.currency)
    }
    val url = product.productUrl?.takeIf { ProductMessage.isValidWebUrl(it) }

    Row(
        modifier = Modifier
            .fillMaxWidth()
            .padding(vertical = 2.dp),
        horizontalArrangement = Arrangement.spacedBy(8.dp),
        verticalAlignment = Alignment.CenterVertically
    ) {
        Column(
            modifier = Modifier.weight(1f),
            verticalArrangement = Arrangement.spacedBy(2.dp)
        ) {
            Text(
                text = BidiDisplayFormatter.isolateTokensInRtlText(product.productName),
                style = MaterialTheme.typography.bodySmall,
                fontWeight = FontWeight.SemiBold,
                color = MaterialTheme.colorScheme.onSurface,
                maxLines = 1,
                overflow = TextOverflow.Ellipsis
            )
            if (!priceLine.isNullOrBlank()) {
                Text(
                    text = BidiDisplayFormatter.isolateTokensInRtlText(priceLine),
                    style = MaterialTheme.typography.labelSmall,
                    color = MaterialTheme.colorScheme.primary
                )
            }
        }
        if (url != null) {
            IconButton(
                onClick = { runCatching { uriHandler.openUri(url) } },
                modifier = Modifier.minimumInteractiveComponentSize()
            ) {
                Icon(
                    imageVector = Icons.AutoMirrored.Filled.OpenInNew,
                    contentDescription = "فتح رابط ${product.productName}",
                    tint = MaterialTheme.colorScheme.primary,
                    modifier = Modifier.size(18.dp)
                )
            }
            IconButton(
                onClick = { onCopyUrl(url) },
                modifier = Modifier.minimumInteractiveComponentSize()
            ) {
                Icon(
                    imageVector = Icons.Filled.ContentCopy,
                    contentDescription = "نسخ رابط ${product.productName}",
                    tint = MaterialTheme.colorScheme.onSurfaceVariant,
                    modifier = Modifier.size(18.dp)
                )
            }
        }
    }
}
