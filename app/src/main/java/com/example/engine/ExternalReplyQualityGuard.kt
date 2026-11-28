package com.example.engine

import com.example.network.smartadvisor.SmartAdvisorResponseParser

/**
 * Deterministic conversational intent & response quality guard for external
 * Smart Advisor / Webhook replies and pre-dispatch validation.
 *
 * Prevents:
 * 1. Sending short acknowledgments ("تم"), timing questions ("ومتي", "متى بيتوفر"),
 *    or restock-notification requests ("بس يتوفر عندكم كلموني") as literal product searches.
 * 2. Recommending uncategorized junk categories ("لا يوجد تصنيف", without-dashtabandi).
 * 3. Semantic category/product mismatches (e.g. "أطباق الصابون" / hardware for "صابون" skincare).
 * 4. Irrelevant "بحثنا لك عن ..." fallback lists that have zero overlap with the requested item.
 * 5. Broken "يمكنك زيارة الرابط" claims when no URL is included in the reply.
 */
object ExternalReplyQualityGuard {

    enum class FollowUpKind {
        NONE,
        ACKNOWLEDGMENT,
        RESTOCK_NOTIFY_REQUEST,
        RESTOCK_TIMING_OR_AVAILABILITY,
        IMAGE_FOLLOWUP,
        PRICE_FOLLOWUP
    }

    data class PreExternalEvaluation(
        val followUpKind: FollowUpKind = FollowUpKind.NONE,
        val shortCircuitReply: String? = null,
        val rewrittenOutboundQuery: String? = null,
        val activeProductHint: String = ""
    )

    data class ExternalPayloadEvaluation(
        val replyText: String,
        val suppressedProductCard: Boolean = false,
        val suppressedCategoryCard: Boolean = false,
        val repairReason: String = ""
    )

    private val DIACRITICS_AND_TATWEEL = Regex("[\u064B-\u065F\u0670\u0640]")
    private val NON_WORD_AR_EN = Regex("""[^\p{L}\p{N}\s]+""")
    private val URL_REGEX = Regex("""https?://[^\s)\]>]+""", RegexOption.IGNORE_CASE)

    private val ACKNOWLEDGMENT_TOKENS = setOf(
        "تم", "تمام", "طيب", "ماشي", "اوك", "اوكي", "اووك", "حسنا",
        "شكرا", "مشكور", "مشكوره", "يعطيك العافيه", "الله يعافيك",
        "تسلم", "يسلمو", "جزاك الله خير", "بالتوفيق",
        "ok", "okay", "done", "thanks", "thank you", "ty"
    )

    private val PURE_TIMING_OR_AVAILABILITY_TOKENS = setOf(
        "متي", "ومتي", "طيب متي", "متي طيب", "ومتي طيب",
        "متي بيتوفر", "متي يتوفر", "طيب متي بيتوفر", "طيب متي يتوفر",
        "بيتوفر", "يتوفر", "متوفر", "في عندكم", "عندكم",
        "بيتوفر عندكم طيب او لا", "يتوفر عندكم طيب او لا",
        "طيب او لا", "او لا", "موجود او لا", "متوفر او لا"
    )

    private val NOTIFY_VERBS = listOf(
        "كلموني", "بلغوني", "خبروني", "علموني", "نبهوني", "اشعروني",
        "تواصلو معي", "تواصلوا معي", "راسلوني", "ارسلو لي", "ارسلوا لي",
        "اتصلو فيني", "اتصلوا فيني", "قولو لي", "قولوا لي"
    )

    private val AVAILABILITY_CUES = listOf(
        "يتوفر", "توفر", "بيتوفر", "متوفر", "وصل", "يوصل", "يجي", "توفروه", "توفرونه",
        "من قبل", "كان عندكم", "يرجع", "بيرجع", "ضروري توفر", "لازم توفر"
    )

    private val IMAGE_FOLLOWUP_CUES = listOf(
        "صورته", "صوره له", "صور له", "ارسلي صورته", "ارسل صورته",
        "ممكن صورته", "وريني صورته", "ابغى صورته", "اشتي صورته", "صوره المنتج"
    )

    private val PRICE_FOLLOWUP_CUES = listOf(
        "بكم سعره", "كم سعره", "سعره كم", "بكم هو", "كم قيمته", "بكم السعر", "كم السعر", "بكم"
    )

    private val UNCATEGORIZED_MARKERS = listOf(
        "لا يوجد تصنيف",
        "بدون تصنيف",
        "غير مصنف",
        "without-dashtabandi",
        "/uncategorized"
    )

    private val SOAP_SKINCARE_TERMS = listOf("صابون", "صابونه", "صوابين", "الورس", "ورس")
    private val HARDWARE_OR_DISH_TERMS = listOf(
        "اطباق الصابون", "طبق صابون", "حامل صابون", "علبه صابون", "صحن صابون",
        "soap-dishes", "soap dish", "ادوات منزليه", "المطبخ", "جهاز او اداه",
        "/hardware/"
    )
    private val USER_WANTS_DISH_TERMS = listOf(
        "طبق", "اطباق", "صحن", "حامل", "علبه", "ستاند", "مطبخ", "ادوات منزليه", "dish", "holder"
    )

    private val SEARCH_HEADER_REGEX = Regex("""بحثنا لك عن\s*[«"]([^»"\n]+)[»"]""")

    private val STOP_WORDS = setOf(
        "في", "من", "على", "عن", "الي", "الى", "مع", "او", "و", "ثم", "هل", "ما", "ماذا",
        "متي", "ومتي", "كيف", "ليش", "لماذا", "وين", "اين", "طيب", "بس", "ايوه", "نعم", "لا",
        "عندكم", "يتوفر", "بيتوفر", "توفر", "توفرو", "توفرون", "متوفر", "كان", "قبل", "بعد", "هذا", "هذه",
        "هنا", "هناك", "ممكن", "وممكن", "وومكن", "ارسلي", "ارسل", "ابغى", "ابغ", "اريد", "اشتي", "اشت", "ابي", "بكم",
        "كم", "سعر", "سعره", "صور", "صوره", "صورته", "طلبي", "الاصلي", "اصلي", "اصل", "لو", "سمحت",
        "ضروري", "المنتج", "منتج", "شئ", "شي", "ايه", "اي", "الو", "ااو", "سلام", "عليكم",
        "السلام", "مرحبا", "اهلا", "تم", "تمام", "توفروه", "توفرونه", "كلموني", "كلمون", "بلغوني", "بلغون", "خبروني", "خبرون"
    )

    fun normalizeArabic(raw: String): String {
        if (raw.isBlank()) return ""
        val collapsed = raw
            .replace(DIACRITICS_AND_TATWEEL, "")
            .replace('أ', 'ا')
            .replace('إ', 'ا')
            .replace('آ', 'ا')
            .replace('ى', 'ي')
            .replace('ة', 'ه')
            .replace("ؤ", "و")
            .replace("ئ", "ي")
            .replace(Regex("(.)\\1{2,}"), "$1")
        return NON_WORD_AR_EN.replace(collapsed, " ")
            .replace(Regex("\\s+"), " ")
            .trim()
            .lowercase()
    }

    fun isUncategorizedTextOrUrl(raw: String?): Boolean {
        if (raw.isNullOrBlank()) return false
        val norm = normalizeArabic(raw)
        val lower = raw.lowercase()
        return UNCATEGORIZED_MARKERS.any { marker ->
            lower.contains(marker) || norm.contains(normalizeArabic(marker))
        }
    }

    fun extractMeaningfulProductTokens(raw: String): Set<String> {
        val norm = normalizeArabic(raw)
        if (norm.isEmpty()) return emptySet()
        return norm.split(' ')
            .asSequence()
            .filter { token ->
                val noAl = if (token.length > 3 && token.startsWith("ال")) token.substring(2) else token
                token !in STOP_WORDS && noAl !in STOP_WORDS
            }
            .map { token ->
                val noAl = if (token.length > 3 && token.startsWith("ال")) token.substring(2) else token
                noAl.trimEnd('ه', 'ي', 'ا', 'ت')
                    .ifBlank { noAl }
            }
            .filter { it.length >= 2 && it !in STOP_WORDS && normalizeArabic(it) !in STOP_WORDS }
            .toSet()
    }

    fun extractCleanProductCandidate(rawMessage: String): String {
        val lines = rawMessage.lines()
            .map { it.trim() }
            .filter { it.isNotEmpty() }
        val joined = lines.joinToString(" ")
            .replace(Regex("""^(?:(?:اا+و|ا+لو|هلو|السلام عليكم|سلام عليكم|مرحبا+|اهلا+|اهلاً|صباح الخير|مساء الخير|طلبي)\s+)+"""), "")
            .replace(Regex("""(?:^|\s)(?:السلام عليكم|سلام عليكم|مرحبا|اهلا)\s+"""), " ")
            .replace(Regex("""^(?:ايوه|نعم|ايه|اي)?\s*(?:ضروري|لازم|يا ليت|يا ريت)\s+(?:توفروا|توفرو|توفر)\s+"""), "")
            .replace(Regex("""^(?:في عندكم|هل يوجد|هل يتوفر|عندكم|ابحث عن|أبحث عن|اريد|أريد|ابي|أبي|ابغى|أبغى|اشتي|أشتي)\s+"""), "")
            .replace(Regex("""\s+(?:في عندكم|عندكم|وبكم.*|وومكن.*|وممكن.*|ترسلي.*|صورته.*|بسعر.*|لو سمحت.*)$"""), "")
            .replace(Regex("""[؟?!.,،]+$"""), "")
            .replace(Regex("\\s+"), " ")
            .trim()
        return if (extractMeaningfulProductTokens(joined).isNotEmpty() && joined.length <= 80) {
            joined
        } else {
            ""
        }
    }

    fun evaluatePreExternal(
        userMessage: String,
        activeProduct: String,
        hasActiveContext: Boolean,
        waitingForCategoryClarification: Boolean = false
    ): PreExternalEvaluation {
        val cleanMsg = userMessage.trim()
        if (cleanMsg.isEmpty()) return PreExternalEvaluation()
        val norm = normalizeArabic(cleanMsg)
        val productLabel = activeProduct.trim().ifBlank {
            extractCleanProductCandidate(cleanMsg)
        }

        // 1. Pure acknowledgments ("تم", "شكراً", "طيب", "تمام")
        if (norm in ACKNOWLEDGMENT_TOKENS) {
            val reply = if (productLabel.isNotBlank()) {
                "يسعدنا خدمتك دائماً! إذا احتجت أي تفاصيل إضافية بخصوص «$productLabel» أو أي منتج آخر في المتجر، أنا هنا لمساعدتك 🌹"
            } else {
                "العفو، يسعدنا تواصلك معنا دائماً! إذا احتجت أي مساعدة في منتجات المتجر لا تتردد في مراسلتنا 🌹"
            }
            return PreExternalEvaluation(
                followUpKind = FollowUpKind.ACKNOWLEDGMENT,
                shortCircuitReply = reply,
                activeProductHint = productLabel
            )
        }

        // 2. Notify-when-back-in-stock request ("بس يتوفر عندكم كلموني", "بلغوني اذا توفر")
        val asksToBeNotified = NOTIFY_VERBS.any { norm.contains(normalizeArabic(it)) } &&
            (AVAILABILITY_CUES.any { norm.contains(normalizeArabic(it)) } || hasActiveContext)
        if (asksToBeNotified) {
            val reply = if (productLabel.isNotBlank()) {
                "أبشر، تم تسجيل رغبتك للتنبيه عند توفر «$productLabel». سيتواصل معك فريق المتجر فور توفره إن شاء الله 🙏"
            } else {
                "أبشر، تم تسجيل طلبك وسيتواصل معك فريق المتجر فور توفر المنتج إن شاء الله 🙏"
            }
            return PreExternalEvaluation(
                followUpKind = FollowUpKind.RESTOCK_NOTIFY_REQUEST,
                shortCircuitReply = reply,
                activeProductHint = productLabel
            )
        }

        // 3. Restock / availability timing question ("ومتي", "طيب متي بيتوفر كان عندكم من قبل", "بيتوفر عندكم طيب او لا")
        val isPureTiming = norm in PURE_TIMING_OR_AVAILABILITY_TOKENS
        val hasTimingOrPreviousHistory = (norm.contains("متي") || norm.contains("من قبل") || norm.contains("طيب او لا")) &&
            (AVAILABILITY_CUES.any { norm.contains(normalizeArabic(it)) } || hasActiveContext)
        val meaningfulTokens = extractMeaningfulProductTokens(cleanMsg)
        if (isPureTiming || (hasTimingOrPreviousHistory && (meaningfulTokens.isEmpty() || productLabel.isNotBlank()))) {
            val reply = if (productLabel.isNotBlank()) {
                "نعتذر منك، لا يتوفر لدينا حالياً موعد مؤكد لتوفر «$productLabel» في المتجر. سنرفع طلبك لفريق المتجر للتحقق من إمكانية توفيره والرد عليك في أقرب وقت."
            } else {
                "نعتذر منك، لا يتوفر لدينا حالياً موعد مؤكد لإعادة توفر المنتج المطلوب. يمكنك كتابة اسم المنتج وسيتحقق فريق المتجر من موعد توفره ويرد عليك قريباً."
            }
            return PreExternalEvaluation(
                followUpKind = FollowUpKind.RESTOCK_TIMING_OR_AVAILABILITY,
                shortCircuitReply = reply,
                activeProductHint = productLabel
            )
        }

        // 4. Restock demand mentioning category/item ("ايوه ضروري توفر صابون")
        val isExplicitRestockUrge = (norm.contains("ضروري توفر") ||
            norm.contains("ضروري توفرو") ||
            norm.contains("لازم توفر") ||
            norm.contains("يا ليت توفر") ||
            norm.contains("يا ريت توفر")) &&
            meaningfulTokens.isNotEmpty()
        if (isExplicitRestockUrge) {
            val subject = productLabel.ifBlank { cleanMsg }
            val reply = "نقدّر اهتمامك بـ «$subject». يظهر أنه غير متوفر حالياً ضمن المنتجات المعروضة في المتجر، وقد سجلنا رغبتك لتوفيره وسيتواصل معك فريق المتجر فور توفره 🙏"
            return PreExternalEvaluation(
                followUpKind = FollowUpKind.RESTOCK_TIMING_OR_AVAILABILITY,
                shortCircuitReply = reply,
                activeProductHint = subject
            )
        }

        // 5. Contextual image follow-up ("ارسلي صورته", "ممكن صورته")
        if (IMAGE_FOLLOWUP_CUES.any { norm == normalizeArabic(it) || norm.contains(normalizeArabic(it)) } &&
            meaningfulTokens.isEmpty()
        ) {
            return if (productLabel.isNotBlank()) {
                PreExternalEvaluation(
                    followUpKind = FollowUpKind.IMAGE_FOLLOWUP,
                    rewrittenOutboundQuery = productLabel,
                    activeProductHint = productLabel
                )
            } else {
                PreExternalEvaluation(
                    followUpKind = FollowUpKind.IMAGE_FOLLOWUP,
                    shortCircuitReply = "يسعدني مساعدتك! ما اسم المنتج الذي ترغب في مشاهدة صورته وتفاصيله؟"
                )
            }
        }

        // 6. Contextual price follow-up ("بكم سعره", "كم سعره")
        if (PRICE_FOLLOWUP_CUES.any { norm == normalizeArabic(it) || (norm.startsWith(normalizeArabic(it)) && meaningfulTokens.isEmpty()) } &&
            !waitingForCategoryClarification
        ) {
            return if (productLabel.isNotBlank()) {
                PreExternalEvaluation(
                    followUpKind = FollowUpKind.PRICE_FOLLOWUP,
                    rewrittenOutboundQuery = "$productLabel - السعر",
                    activeProductHint = productLabel
                )
            } else {
                PreExternalEvaluation(
                    followUpKind = FollowUpKind.PRICE_FOLLOWUP,
                    shortCircuitReply = "أهلاً بك! ما اسم المنتج الذي ترغب في معرفة سعره لأزودك بالتفاصيل فوراً؟"
                )
            }
        }

        return PreExternalEvaluation(activeProductHint = productLabel)
    }

    fun isSoapVsDishMismatch(
        userQuery: String,
        replyText: String,
        categoryName: String = "",
        categoryUrl: String? = null,
        categoryPath: String = ""
    ): Boolean {
        val normQuery = normalizeArabic(userQuery)
        val wantsSoap = SOAP_SKINCARE_TERMS.any { normQuery.contains(normalizeArabic(it)) }
        if (!wantsSoap) return false
        val userExplicitlyAskedForDish = USER_WANTS_DISH_TERMS.any { normQuery.contains(normalizeArabic(it)) }
        if (userExplicitlyAskedForDish) return false

        val combinedTarget = normalizeArabic("$replyText $categoryName $categoryPath ${categoryUrl.orEmpty()}")
        val rawUrlLower = categoryUrl.orEmpty().lowercase()
        val rawReplyLower = replyText.lowercase()
        return HARDWARE_OR_DISH_TERMS.any { marker ->
            combinedTarget.contains(normalizeArabic(marker)) ||
                rawUrlLower.contains(marker) ||
                rawReplyLower.contains(marker)
        }
    }

    fun hasBrokenVisitLinkPromise(replyText: String): Boolean {
        if (replyText.isBlank()) return false
        val hasUrl = URL_REGEX.containsMatchIn(replyText)
        if (hasUrl) return false
        val norm = normalizeArabic(replyText)
        return norm.contains("زياره الرابط") ||
            norm.contains("الرابط التالي") ||
            norm.contains("عبر الرابط") ||
            norm.contains("الرابط للحصول")
    }

    fun guardExternalPayload(
        userMessage: String,
        activeProduct: String,
        followUpKind: FollowUpKind,
        rawReplyText: String,
        parsedPayload: SmartAdvisorResponseParser.ParsedPayload?
    ): ExternalPayloadEvaluation {
        val cleanReply = rawReplyText.trim()
        val subject = activeProduct.trim().ifBlank { extractCleanProductCandidate(userMessage) }
        val catName = parsedPayload?.categoryName.orEmpty()
        val catPath = parsedPayload?.categoryPath.orEmpty()
        val catUrl = parsedPayload?.categoryUrl ?: parsedPayload?.categoryCard?.url

        // 1. Block "لا يوجد تصنيف" / without-dashtabandi / uncategorized
        if (isUncategorizedTextOrUrl(cleanReply) ||
            isUncategorizedTextOrUrl(catName) ||
            isUncategorizedTextOrUrl(catUrl) ||
            isUncategorizedTextOrUrl(parsedPayload?.categoryCard?.title)
        ) {
            val fallback = buildUnavailableFallback(subject, followUpKind)
            return ExternalPayloadEvaluation(
                replyText = fallback,
                suppressedProductCard = true,
                suppressedCategoryCard = true,
                repairReason = "blocked_uncategorized_category"
            )
        }

        // 2. Block soap -> soap-dishes / hardware kitchen mismatch
        if (isSoapVsDishMismatch(
                userQuery = "$userMessage $subject",
                replyText = cleanReply,
                categoryName = catName,
                categoryUrl = catUrl,
                categoryPath = catPath
            )
        ) {
            val fallback = if (subject.isNotBlank()) {
                "عذراً، لم نعثر على «$subject» متوفراً ضمن منتجات الصابون والعناية بالبشرة حالياً في المتجر. يمكنك ذكر نوع آخر من الصابون أو سيتحقق فريق المتجر من توفره لك قريباً."
            } else {
                "عذراً، لم نعثر على الصابون المطلوب متوفراً حالياً في قسم العناية بالبشرة. سيتحقق فريق المتجر من توفره ويرد عليك قريباً."
            }
            return ExternalPayloadEvaluation(
                replyText = fallback,
                suppressedProductCard = true,
                suppressedCategoryCard = true,
                repairReason = "blocked_soap_dish_mismatch"
            )
        }

        // 3. Block irrelevant "بحثنا لك عن «...»" search results when items don't match requested product
        val searchHeaderMatch = SEARCH_HEADER_REGEX.find(cleanReply)
        if (searchHeaderMatch != null) {
            val echoedQuery = searchHeaderMatch.groupValues[1]
            val echoedTokens = extractMeaningfulProductTokens(echoedQuery)
            val queryTokens = extractMeaningfulProductTokens("$subject $userMessage")
            val candidateProductText = buildString {
                if (parsedPayload != null && parsedPayload.products.isNotEmpty()) {
                    parsedPayload.products.forEach {
                        append(it.productName).append(' ').append(it.productUrl.orEmpty()).append(' ')
                    }
                } else {
                    cleanReply.lines()
                        .filter { it.trim().startsWith("•") || it.contains("http") }
                        .forEach { append(it).append(' ') }
                }
            }
            val resultTokens = extractMeaningfulProductTokens(candidateProductText)
            val hasMeaningfulOverlap = queryTokens.isNotEmpty() &&
                queryTokens.any { qt ->
                    resultTokens.any { rt -> rt == qt || (qt.length >= 4 && rt.contains(qt)) || (rt.length >= 4 && qt.contains(rt)) }
                }

            if (echoedTokens.isEmpty() || queryTokens.isEmpty() || !hasMeaningfulOverlap) {
                val fallback = buildUnavailableFallback(subject, followUpKind)
                return ExternalPayloadEvaluation(
                    replyText = fallback,
                    suppressedProductCard = true,
                    suppressedCategoryCard = true,
                    repairReason = "blocked_irrelevant_search_results"
                )
            }
        }

        // 4. Fix broken "زيارة الرابط" claim without any URL in message
        if (hasBrokenVisitLinkPromise(cleanReply)) {
            val repaired = when {
                followUpKind == FollowUpKind.IMAGE_FOLLOWUP && subject.isNotBlank() ->
                    "عذراً، لا تتوفر لدينا صورة أو صفحة مفعّلة للمنتج «$subject» حالياً، وسيتواصل معك فريق المتجر لتزويدك بالصورة والتفاصيل قريباً."
                subject.isNotBlank() ->
                    "عذراً، لا تتوفر صورة للمنتج «$subject» حالياً في نظام الرد الآلي، وسيتواصل معك فريق المتجر لتزويدك بالتفاصيل."
                else ->
                    "عذراً، لا أستطيع إرسال الصور حالياً ولا يتوفر رابط مباشر للمنتج، وسيتواصل معك فريق المتجر لتزويدك بالتفاصيل."
            }
            return ExternalPayloadEvaluation(
                replyText = repaired,
                suppressedProductCard = true,
                suppressedCategoryCard = false,
                repairReason = "fixed_missing_url_claim"
            )
        }

        return ExternalPayloadEvaluation(replyText = cleanReply)
    }

    private fun buildUnavailableFallback(
        subject: String,
        followUpKind: FollowUpKind
    ): String {
        val cleanSubject = subject.trim()
        return when (followUpKind) {
            FollowUpKind.PRICE_FOLLOWUP -> if (cleanSubject.isNotBlank()) {
                "نعتذر منك، لم يظهر لنا سعر مسجل حالياً لـ «$cleanSubject» في المتجر، وسيتحقق فريق المتجر من السعر والتوفر ويرد عليك قريباً."
            } else {
                "أهلاً بك! ما اسم المنتج الذي ترغب في معرفة سعره لأتحقق لك من تفاصيله؟"
            }
            FollowUpKind.IMAGE_FOLLOWUP -> if (cleanSubject.isNotBlank()) {
                "عذراً، لم نعثر على عرض متاح بصورة للمنتج «$cleanSubject» حالياً في المتجر، وسيتواصل معك فريق المتجر لتزويدك بالصورة والتفاصيل."
            } else {
                "يسعدني مساعدتك! ما اسم المنتج الذي ترغب في مشاهدة صورته؟"
            }
            FollowUpKind.RESTOCK_TIMING_OR_AVAILABILITY -> if (cleanSubject.isNotBlank()) {
                "نعتذر منك، لا يتوفر حالياً في المتجر عرض مؤكد أو موعد لتوفر «$cleanSubject». سيتحقق فريق المتجر من إمكانية توفيره ويرد عليك قريباً."
            } else {
                "نعتذر منك، لم نتمكن من تحديد توفر المنتج المطلوب حالياً. يمكنك ذكر اسم المنتج وسيتحقق فريق المتجر منه في أقرب وقت."
            }
            else -> if (cleanSubject.isNotBlank()) {
                "عذراً، لم نعثر على «$cleanSubject» متوفراً حالياً في المتجر. سيتحقق فريق المتجر من توفره ويرد عليك في أقرب وقت."
            } else {
                "أهلاً بك! يسعدني مساعدتك في متجرنا، اكتب اسم المنتج أو القسم الذي تبحث عنه وسأعرض لك الخيارات المتوفرة فوراً."
            }
        }
    }
}
