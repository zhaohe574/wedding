import {
    HOME_MEDIA_SHOWCASE_DEFAULTS,
    HOME_WIDGET_TITLES,
    type HomeMediaShowcaseContent
} from '@shared/contracts/decorate'

/**
 * 首页图文视频橱窗（home-media-showcase）。
 *
 * 真机消费 `enabled / height / autoplay / interval / data[]`：
 * 图片与视频混排，横向轮播；默认 data 留空，运营没配素材时整块不显示。
 */
export default () => {
    /** 深拷贝：避免与契约常量共享 data 数组 */
    const defaults = JSON.parse(
        JSON.stringify(HOME_MEDIA_SHOWCASE_DEFAULTS)
    ) as HomeMediaShowcaseContent

    return {
        title: HOME_WIDGET_TITLES['home-media-showcase'],
        name: 'home-media-showcase',
        pageScope: ['home'],
        content: defaults,
        styles: {}
    }
}
